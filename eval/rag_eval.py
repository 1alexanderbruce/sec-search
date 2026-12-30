#!/usr/bin/env python3
"""Compare retrieval set-ups for SEC Search on FinanceBench questions (the 15 filings in filings/).

Arms (the answer prompt, model and context budget are identical; only retrieval differs):
  live    words-based chunks of about 1,000 characters with 200 overlap (the app's pre-processing path; its single-company path uses 2,000/300), embeddings, cosine top-20
  hybrid  the same chunks, ranked by BM25 and cosine similarity combined by reciprocal rank fusion, top-20
  oracle  (upper bound for the answering step) the benchmark's own evidence page is given instead of retrieved chunks
  wide    hybrid retrieval but top-60 chunks (three times the context)
  live40/live60  the live set-up at 40 / 60 chunks
  multi   the model writes 2-4 focused queries; they and the question retrieve round robin to 40 chunks (cosine)
  table   table-aware chunks (a table stays whole with its heading; text in paragraph-sized chunks), BM25 + cosine fusion, filled up to the same 20,000-character budget

Scores: retrieval (do the retrieved chunks contain the evidence's numbers?), and answer correctness (a model judge given the gold answer, plus an automatic number match).

    python get_filings.py               # once: download the 15 filings from EDGAR (needs financebench/financebench_open_source.jsonl, see README)
    python rag_eval.py embed            # chunk and embed every filing (cached)
    python rag_eval.py run [--limit N]  # answer + judge every question for every arm (cached, resumable)
    python rag_eval.py report

Settings come from the environment (or a .env file next to this script): LLM_API_KEY, LLM_BASE_URL, LLM_MODEL, EMBED_MODEL, optional EMBED_BASE_URL, EMBED_API_KEY, LLM_PROXY.
"""
import json
import math
import os
import re
import sys
import threading
import time
from collections import Counter
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path

import numpy as np
import requests

EVAL = Path(__file__).resolve().parent
CACHE = EVAL / "cache"; CACHE.mkdir(exist_ok=True)


def load_dotenv():
    for p in (EVAL / ".env", EVAL.parent / ".env"):
        if p.is_file():
            for line in p.read_text().splitlines():
                line = line.strip()
                if line and not line.startswith("#") and "=" in line:
                    k, v = line.split("=", 1)
                    os.environ.setdefault(k.strip(), v.strip().strip("\"'"))


load_dotenv()


def need(name):
    v = os.environ.get(name)
    if not v:
        sys.exit(f"Set {name} in the environment or in .env (see .env.example).")
    return v


LLM_BASE = os.environ.get("LLM_BASE_URL", "").rstrip("/")
EMBED_BASE = (os.environ.get("EMBED_BASE_URL") or LLM_BASE).rstrip("/")
LLM_MODEL, EMBED_MODEL = os.environ.get("LLM_MODEL", ""), os.environ.get("EMBED_MODEL", "")
EMBED_URL, CHAT_URL = EMBED_BASE + "/embeddings", LLM_BASE + "/chat/completions"
CONTEXT_BUDGET = 20000       # characters of retrieved text sent to the model (live: 20 chunks of at most 1,000)
ARMS = ["live", "live40", "live60", "multi", "hybrid", "table", "oracle", "wide"]
K_OF = {"live": 20, "live40": 40, "live60": 60, "multi": 40}
_lock = threading.Lock()


def api_key(url):
    return os.environ.get("EMBED_API_KEY") or need("LLM_API_KEY") if url == EMBED_URL else need("LLM_API_KEY")


def proxies():
    p = os.environ.get("LLM_PROXY")
    return {"http": p, "https": p} if p else None


def post(url, payload, tries=5, timeout=180):
    for n in range(tries):
        try:
            r = requests.post(url, headers={"Authorization": f"Bearer {api_key(url)}", "Content-Type": "application/json"}, json=payload, timeout=timeout, proxies=proxies())
            if r.status_code == 200:
                return r.json()
            if r.status_code in (400, 401, 403):
                raise RuntimeError(f"HTTP {r.status_code}: {r.text[:200]}")
        except requests.RequestException:
            pass
        time.sleep(2 * (n + 1))
    raise RuntimeError("API failed after retries")


def embed(texts):
    data = post(EMBED_URL, {"model": EMBED_MODEL, "input": texts})
    return [d["embedding"] for d in data["data"]]


def chat(system, user, max_tokens=1500):
    data = post(CHAT_URL, {"model": LLM_MODEL, "max_tokens": max_tokens, "temperature": 0.1, "messages": [{"role": "system", "content": system}, {"role": "user", "content": user}]})
    return data["choices"][0]["message"]["content"]


# ---------------------------------------------------------------------------------------------- chunking
def chunk_live(text, size=1000, overlap=200):
    """The live tool's chunk_text(): words, each counted with a space, 200/5 = 40 words of overlap."""
    chunks, cur, length = [], [], 0
    for w in re.split(r"\s+", text):
        wl = len(w) + 1
        if length + wl > size and cur:
            chunks.append(" ".join(cur))
            cur = cur[-int(overlap / 5):]
            length = len(" ".join(cur))
        cur.append(w); length += wl
    if cur:
        chunks.append(" ".join(cur))
    return chunks


def chunk_table_aware(text, para_max=1500, table_max=3500):
    """Consecutive 'a | b | c' lines stay together (with the two lines before them as a heading); other lines are packed into paragraphs of at most para_max characters."""
    lines = [l.rstrip() for l in text.splitlines()]
    chunks, i = [], 0
    buf = []

    def flush():
        nonlocal buf
        s = "\n".join(buf).strip()
        if s:
            chunks.append(s)
        buf = []
    while i < len(lines):
        if " | " in lines[i]:
            flush()
            head = [l for l in lines[max(0, i - 2): i] if l.strip() and " | " not in l]
            block = []
            while i < len(lines) and (" | " in lines[i] or not lines[i].strip()):
                if lines[i].strip():
                    block.append(lines[i])
                i += 1
            cur = list(head)
            size = sum(len(l) for l in cur)
            for l in block:
                if size + len(l) > table_max and len(cur) > len(head):
                    chunks.append("\n".join(cur)); cur = list(head); size = sum(len(x) for x in cur)
                cur.append(l); size += len(l) + 1
            chunks.append("\n".join(cur))
        else:
            if sum(len(b) for b in buf) + len(lines[i]) > para_max:
                flush()
            if lines[i].strip():
                buf.append(lines[i])
            i += 1
    flush()
    return [c for c in chunks if len(c) > 40]


# ---------------------------------------------------------------------------------------------- indexes
def tokenize(s):
    return re.findall(r"[a-z0-9$%.,()-]+", s.lower())


class Index:
    def __init__(self, chunks, vecs):
        self.chunks, self.V = chunks, np.asarray(vecs, dtype=np.float32)
        self.V /= np.linalg.norm(self.V, axis=1, keepdims=True) + 1e-9
        self.toks = [tokenize(c) for c in chunks]
        self.df = Counter(t for ts in self.toks for t in set(ts))
        self.len = np.array([len(t) for t in self.toks], dtype=np.float32); self.avg = self.len.mean() or 1.0
        self.tf = [Counter(t) for t in self.toks]

    def bm25(self, q, k1=1.5, b=0.75):
        N, scores = len(self.chunks), np.zeros(len(self.chunks), dtype=np.float32)
        for t in set(tokenize(q)):
            df = self.df.get(t, 0)
            if not df:
                continue
            idf = math.log(1 + (N - df + 0.5) / (df + 0.5))
            for i, tf in enumerate(self.tf):
                f = tf.get(t)
                if f:
                    scores[i] += idf * f * (k1 + 1) / (f + k1 * (1 - b + b * self.len[i] / self.avg))
        return scores

    def cosine(self, qv):
        q = np.asarray(qv, dtype=np.float32); q /= np.linalg.norm(q) + 1e-9
        return self.V @ q


def rank_cosine(idx, qv):
    return list(np.argsort(-idx.cosine(qv)))


def rank_fusion(idx, q, qv, c=60):
    r_dense, r_bm = rank_cosine(idx, qv), list(np.argsort(-idx.bm25(q)))
    score = Counter()
    for r in (r_dense[:200], r_bm[:200]):
        for pos, i in enumerate(r):
            score[i] += 1.0 / (c + pos + 1)
    return [i for i, _ in score.most_common()]


PLAN = """A user asked a question about SEC filings. The search tool finds passages by similarity to a short query, so a question that needs several figures (different periods, line items or filings) is better answered by several focused searches.
Question: {q}
Write 2 to 4 short search queries (each under 25 words) that together retrieve everything needed to answer: one per figure, period or line item the answer depends on, using the wording the filing would use (statement names, line-item names, years). Reply with a JSON list of strings only."""


def plan_queries(q):
    f = CACHE / f"plan_{q['financebench_id']}.json"
    if f.exists():
        return json.loads(f.read_text())
    try:
        subs = json.loads(re.search(r"\[.*\]", chat("You plan searches.", PLAN.format(q=q["question"]), 400), re.S).group(0))
        subs = [str(x) for x in subs if str(x).strip()][:4]
    except Exception:
        subs = []
    vecs = embed(subs) if subs else []
    out = {"queries": subs, "vecs": vecs}
    f.write_text(json.dumps(out))
    return out


def multi_order(idx, q, qv, total=40):
    """Original question plus each planned query retrieve in turn (round robin) until `total` distinct chunks; the planner's queries add coverage, they do not replace the question."""
    plan = plan_queries(q)
    lists = [rank_cosine(idx, qv)] + [rank_cosine(idx, v) for v in plan["vecs"]]
    seen, order, depth = set(), [], 0
    while len(order) < total and depth < len(lists[0]):
        for lst in lists:
            i = lst[depth]
            if i not in seen:
                seen.add(i); order.append(i)
                if len(order) >= total:
                    break
        depth += 1
    return order


def pick_context(idx, order, arm):
    if arm == "wide":
        return [idx.chunks[i][:2000] for i in order[:60]]
    if arm in K_OF or arm == "hybrid":
        return [idx.chunks[i][:2000] for i in order[:K_OF.get(arm, 20)]]       # the live tool: top k, each cut to 2,000 characters
    out, used = [], 0
    for i in order:
        c = idx.chunks[i]
        if used + len(c) > CONTEXT_BUDGET and out:
            continue
        out.append(c); used += len(c)
        if used >= CONTEXT_BUDGET * 0.97:
            break
    return out


# ---------------------------------------------------------------------------------------------- data
def load_questions():
    docs = {p.stem for p in (EVAL / "filings").glob("*.txt")}
    rows = [json.loads(l) for l in open(EVAL / "financebench" / "financebench_open_source.jsonl", encoding="utf-8") if l.strip()]
    return [r for r in rows if r["doc_name"] in docs]


def build_index(doc, arm):
    kind = "table" if arm == "table" else "live"
    cache = CACHE / f"{doc}.{kind}.npz"
    text = (EVAL / "filings" / f"{doc}.txt").read_text()
    chunks = chunk_table_aware(text) if kind == "table" else chunk_live(text)
    if cache.exists():
        z = np.load(cache, allow_pickle=True)
        if len(z["V"]) == len(chunks):
            return Index(chunks, z["V"])
    batches = [chunks[i:i + 50] for i in range(0, len(chunks), 50)]
    with ThreadPoolExecutor(4) as ex:
        vecs = [v for b in ex.map(embed, batches) for v in b]
    np.savez(cache, V=np.asarray(vecs, dtype=np.float32))
    return Index(chunks, vecs)


def nums(s):
    return {n.replace(",", "") for n in re.findall(r"\d[\d,]*\.?\d*", s) if len(n.replace(",", "").replace(".", "")) >= 3}


def coverage(context_chunks, evidence):
    ev = nums(evidence)
    if not ev:
        return 1.0
    flat = " ".join(context_chunks).replace(",", "")
    return sum(1 for n in ev if n in flat) / len(ev)


def auto_number_match(gold, answer):
    g = [float(x) for x in nums(gold) if re.fullmatch(r"\d+\.?\d*", x)] or [float(x) for x in re.findall(r"\d+\.?\d*", gold.replace(",", ""))]
    a = [float(x) for x in re.findall(r"\d+\.?\d*", answer.replace(",", ""))]
    if not g:
        return None
    return all(any(abs(x - y) <= max(0.005 * abs(x), 0.0051) for y in a) for x in g[:2])


SYSTEM = "You are a financial analyst expert at analyzing SEC filings. Provide detailed, accurate answers based on the provided context."
JUDGE = """You are grading an answer to a question about an SEC filing against a reference answer.
Question: {q}
Reference answer: {gold}
Reference justification: {just}
Answer to grade:
{ans}

Mark the answer correct if it gives the same result as the reference answer: numbers must match after rounding to the precision the reference uses (units may be shown differently, for example $1.58 billion and 1,577 million); a calculation must reach the same value; for a yes/no or qualitative question the conclusion must agree. Mark it incorrect if it is missing, says the information is not available, or gives a different value. Reply with one JSON object: {{"correct": true or false, "reason": "one sentence"}}"""


def answer_one(arm, q, idx, qv):
    f = CACHE / f"ans_{arm}_{q['financebench_id']}.json"
    if f.exists():
        return json.loads(f.read_text())
    question = q["question"]
    if arm == "oracle":
        ctx = [e.get("evidence_text_full_page") or e["evidence_text"] for e in q["evidence"]]
    else:
        order = multi_order(idx, q, qv, K_OF["multi"]) if arm == "multi" else rank_cosine(idx, qv) if arm in K_OF else rank_fusion(idx, question, qv)
        ctx = pick_context(idx, order, arm)
    ev = " ".join(e["evidence_text"] for e in q["evidence"])
    context = "\n\n".join(f"[{i + 1}] {c}" for i, c in enumerate(ctx))
    ans = chat(SYSTEM, f"Context from SEC filings:\n\n{context}\n\nQuestion: {question}\n\nPlease provide a comprehensive answer based on the context above.")
    try:
        judged = json.loads(re.search(r"\{.*\}", chat("You are a careful grader.", JUDGE.format(q=question, gold=q["answer"], just=q.get("justification") or "", ans=ans[:3500]), 300), re.S).group(0))
    except Exception:
        judged = {"correct": None, "reason": "judge failed"}
    out = {"id": q["financebench_id"], "arm": arm, "doc": q["doc_name"], "type": q["question_type"], "reasoning": q.get("question_reasoning"), "retrieval_cov": round(coverage(ctx, ev), 3),
           "context_chars": sum(len(c) for c in ctx), "answer": ans, "judge": judged, "auto": auto_number_match(q["answer"], ans), "gold": q["answer"]}
    f.write_text(json.dumps(out))
    return out


def main():
    if len(sys.argv) < 2 or sys.argv[1] not in ("embed", "run", "report"):
        sys.exit(__doc__)
    cmd = sys.argv[1]
    if cmd in ("embed", "run"):
        for name in ("LLM_API_KEY", "LLM_BASE_URL", "LLM_MODEL", "EMBED_MODEL"):
            need(name)
    qs = load_questions()
    if "--limit" in sys.argv:
        qs = qs[: int(sys.argv[sys.argv.index("--limit") + 1])]
    docs = sorted({q["doc_name"] for q in qs})
    if cmd == "embed":
        for d in docs:
            for arm in ("live", "table"):
                t0 = time.time(); idx = build_index(d, arm)
                print(f"{d:28} {arm:6} {len(idx.chunks):6} chunks  {time.time() - t0:5.0f}s", flush=True)
    elif cmd == "run":
        qcache = CACHE / "qvecs.json"
        qv = json.load(open(qcache)) if qcache.exists() else {}
        todo = [q for q in qs if q["question"] not in qv]
        for i in range(0, len(todo), 50):
            for q, v in zip(todo[i:i + 50], embed([q["question"] for q in todo[i:i + 50]])):
                qv[q["question"]] = v
        qcache.write_text(json.dumps(qv))
        indexes = {(d, k): build_index(d, "table" if k == "table" else "live") for d in docs for k in ("live", "table")}
        jobs = [(arm, q) for q in qs for arm in ARMS]
        def work(job):
            arm, q = job
            try:
                return answer_one(arm, q, indexes[(q["doc_name"], "table" if arm == "table" else "live")], qv[q["question"]])
            except Exception as exc:
                print("failed", arm, q["financebench_id"], str(exc)[:100], flush=True); return None
        with ThreadPoolExecutor(4) as ex:
            for n, r in enumerate(ex.map(work, jobs), 1):
                if n % 20 == 0:
                    print(f"{n}/{len(jobs)} done", flush=True)
    else:
        report(qs)


def report(qs):
    print("=== financebench ===")
    report_suite(qs)


def report_suite(qs):
    rows = [json.loads(p.read_text()) for p in CACHE.glob("ans_*.json")]
    ids = {q["financebench_id"] for q in qs}
    rows = [r for r in rows if r["id"] in ids]
    print(f"{len(ids)} questions; {len(rows)} answers\n")
    print(f"{'arm':8}{'n':>4} {'retrieval>=80%':>15} {'mean coverage':>14} {'judge correct':>14} {'auto number':>12}")
    for arm in ARMS:
        r = [x for x in rows if x["arm"] == arm]
        if not r:
            continue
        ok = [x for x in r if x["judge"].get("correct") is not None]
        auto = [x for x in r if x["auto"] is not None]
        print(f"{arm:8}{len(r):4} {sum(x['retrieval_cov'] >= 0.8 for x in r) / len(r):15.0%} {np.mean([x['retrieval_cov'] for x in r]):14.2f} "
              f"{sum(bool(x['judge']['correct']) for x in ok) / max(1, len(ok)):14.0%} {sum(bool(x['auto']) for x in auto) / max(1, len(auto)):12.0%}")
    print("\nby question reasoning (judge correct):")
    for kind in sorted({(x['reasoning'] or 'other')[:34] for x in rows}):
        line = f"  {kind:36}"
        for arm in ARMS:
            r = [x for x in rows if x["arm"] == arm and (x['reasoning'] or 'other')[:34] == kind and x["judge"].get("correct") is not None]
            line += f" {arm}:{(sum(bool(x['judge']['correct']) for x in r) / len(r)) if r else float('nan'):4.0%} (n={len(r)})"
        print(line)


if __name__ == "__main__":
    main()

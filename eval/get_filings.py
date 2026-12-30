#!/usr/bin/env python3
"""Download the SEC filings behind the chosen FinanceBench documents from EDGAR (one request per filing plus the submissions list per company, spaced 0.3 s) and
convert them to text (tables as 'a | b | c' rows). Then check each filing really contains the benchmark's evidence.

Needs SEC_USER_AGENT in the environment, for example "Your Name your.email@example.com" (the SEC requires it); optional SEC_PROXY.
Needs financebench/financebench_open_source.jsonl (see README)."""
import json, os, re, sys, time
from pathlib import Path

import requests

OUT = Path(__file__).resolve().parent; (OUT / "filings").mkdir(exist_ok=True)
UA = os.environ.get("SEC_USER_AGENT", "").strip()
if not UA:
    sys.exit('Set SEC_USER_AGENT (for example "Your Name your.email@example.com"); the SEC requires it.')
PROXIES = {"http": os.environ["SEC_PROXY"], "https": os.environ["SEC_PROXY"]} if os.environ.get("SEC_PROXY") else None


class Resp:
    def __init__(self, r):
        self.content, self._r = r.content, r

    def json(self):
        return self._r.json()


class Fetcher:
    def get(self, url, tries=3):
        for n in range(tries):
            try:
                r = requests.get(url, headers={"User-Agent": UA, "Accept-Encoding": "gzip, deflate"}, timeout=60, proxies=PROXIES)
                if r.status_code == 200:
                    time.sleep(0.3)
                    return Resp(r)
            except requests.RequestException:
                pass
            time.sleep(2 * (n + 1))
        return None


def html_to_text(data):
    from bs4 import BeautifulSoup
    soup = BeautifulSoup(data, "lxml")
    for tag in soup(["script", "style", "head"]):
        tag.decompose()
    for tag in soup.find_all(re.compile(r"^ix:header$", re.I)):  # inline XBRL hidden block
        tag.decompose()
    for tr in soup.find_all("tr"):  # keep table rows on one line
        cells = [c.get_text(" ", strip=True) for c in tr.find_all(["td", "th"])]
        tr.replace_with(soup.new_string(" | ".join(c for c in cells if c) + "\n"))
    text = soup.get_text("\n")
    text = re.sub(r"[ \t\xa0]+", " ", text)
    text = re.sub(r"\n\s*\n+", "\n\n", text)
    return text.strip()

# FinanceBench doc name -> (CIK, form, report date)
DOCS = {
    "AMD_2022_10K": (2488, "10-K", "2022-12-31"), "AMERICANEXPRESS_2022_10K": (4962, "10-K", "2022-12-31"), "BOEING_2022_10K": (12927, "10-K", "2022-12-31"),
    "PEPSICO_2022_10K": (77476, "10-K", "2022-12-31"), "AMCOR_2023_10K": (1748790, "10-K", "2023-06-30"), "3M_2022_10K": (66740, "10-K", "2022-12-31"),
    "3M_2023Q2_10Q": (66740, "10-Q", "2023-06-30"), "AES_2022_10K": (874761, "10-K", "2022-12-31"), "BESTBUY_2023_10K": (764478, "10-K", "2023-01-28"),
    "BESTBUY_2024Q2_10Q": (764478, "10-Q", "2023-07-29"), "CVSHEALTH_2022_10K": (64803, "10-K", "2022-12-31"), "JOHNSON_JOHNSON_2022_10K": (200406, "10-K", "2023-01-01"),
    "PFIZER_2021_10K": (78003, "10-K", "2021-12-31"), "Pfizer_2023Q2_10Q": (78003, "10-Q", "2023-07-02"), "VERIZON_2022_10K": (732712, "10-K", "2022-12-31"),
}
f = Fetcher()
subs = {}
rows = [json.loads(l) for l in open(OUT / "financebench" / "financebench_open_source.jsonl", encoding="utf-8") if l.strip()]
for name, (cik, form, rdate) in DOCS.items():
    dest = OUT / "filings" / f"{name}.txt"
    if dest.exists():
        continue
    if cik not in subs:
        subs[cik] = f.get(f"https://data.sec.gov/submissions/CIK{cik:010d}.json").json()
    recent = subs[cik]["filings"]["recent"]
    cands = [i for i in range(len(recent["form"])) if recent["form"][i] == form and recent["reportDate"][i][:7] == rdate[:7]]
    if not cands:  # older filings sit in the extra history files
        for extra in subs[cik]["filings"].get("files", []):
            r = f.get("https://data.sec.gov/submissions/" + extra["name"]).json()
            idx = [i for i in range(len(r["form"])) if r["form"][i] == form and r["reportDate"][i][:7] == rdate[:7]]
            if idx:
                recent, cands = r, idx; break
    if not cands:
        print(name, "NOT FOUND in submissions", form, rdate); continue
    i = cands[0]
    acc, doc = recent["accessionNumber"][i], recent["primaryDocument"][i]
    url = f"https://www.sec.gov/Archives/edgar/data/{cik}/{acc.replace('-', '')}/{doc}"
    r = f.get(url)
    if r is None:
        print(name, "download failed", url); continue
    text = html_to_text(r.content)
    dest.write_text(text)
    (OUT / "filings" / f"{name}.json").write_text(json.dumps({"url": url, "accession": acc, "report_date": recent["reportDate"][i], "chars": len(text)}))
    print(name, acc, recent["reportDate"][i], f"{len(text):,} chars")
    time.sleep(0.3)

def nums(s):
    return {n.replace(",", "") for n in re.findall(r"\d[\d,]*\.?\d*", s) if len(n.replace(",", "").replace(".", "")) >= 3}
print("\nevidence check (share of the evidence's numbers found in the filing text):")
for r in rows:
    if r["doc_name"] in DOCS and (OUT / "filings" / f"{r['doc_name']}.txt").exists():
        text = (OUT / "filings" / f"{r['doc_name']}.txt").read_text()
        flat = text.replace(",", "")
        ev = nums(" ".join(e["evidence_text"] for e in r["evidence"]))
        share = (sum(1 for n in ev if n in flat) / len(ev)) if ev else 1.0
        r["_share"] = share
bad = [(r["financebench_id"], r["doc_name"], round(r["_share"], 2)) for r in rows if "_share" in r and r["_share"] < 0.6]
ok = sum(1 for r in rows if "_share" in r and r["_share"] >= 0.6)
print(ok, "questions with evidence found;", len(bad), "weak:", bad[:12])

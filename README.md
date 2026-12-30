# SEC Search

A small PHP web app for asking questions about SEC filings. You pick a company (or several), the form types and a date range; the app downloads the filings from EDGAR, splits them into passages, embeds them, and answers your questions with a language model that is shown only the most relevant passages and cites them as numbered context.

It also has a batch mode (the same questions across several companies, exported to CSV with an AI-written summary) and a pre-processing mode that builds the search indexes ahead of time.

## Features

- Filing text extraction from the main document, tables, and (optionally) HTML and PDF exhibits; chart and image reading through a vision-capable model (off unless configured).
- Embedding search over passages of about 2,000 characters with a 300-character overlap (1,000 and 200 in pre-processing), stored as one JSON file per set of filings. The evaluation below used 1,000-character passages with 200 overlap, so absolute scores for the app itself will differ somewhat.
- **Multi-search** (on by default, a checkbox in the Q&A options). The model first writes 2 to 4 focused search queries for the question (for example one per year or line item). The question and each query then retrieve in turn until the chosen number of passages is reached. It costs one extra model call and one embedding call per question and helps most when an answer needs several figures.
- Adjustable number of passages (default 40, maximum 60; see `config.php`).
- Per-session limits on questions, estimated cost and request rate (`config.php`), and a cache size limit with automatic clean-up.
- Per-user progress bar for long operations (loading filings, batch runs).

## Screenshots

These come from a local run on a public SEC filing (Affirm's earnings-release 8-K filed 2026-11-05). The answer is model output and may contain errors; check figures against the filing.

**1. Choose a company, form types and dates, then find the filings.**

![Setup: ticker, form types, date range and filing list](docs/images/01-setup.png)

**2. Pick the filing and load it.** The app downloads it from EDGAR, splits it into passages and embeds them.

![Filing loaded and ready for questions](docs/images/02-filings-loaded.png)

**3. Ask a question.** The advanced settings show the number of passages (40 by default) and the multi-search option.

![Question and advanced settings](docs/images/03-options.png)

**4. Read the answer.** With multi-search on, the page lists the searches the model wrote before answering.

![Answer with the searches that were run](docs/images/04-answer.png)

## Does it work? A retrieval evaluation

`eval/` holds the harness used to compare retrieval set-ups on a public benchmark: 60 questions from the FinanceBench open sample over 15 SEC filings (10-K and 10-Q). All arms use the same answer model, prompt and judge; only retrieval differs. Answers were graded by a model judge given the reference answer (reading the cases where it disagreed with an automatic number match, the judge was right in all of the 7 checked in the multi-search arm).

| Arm | What it is | Answers judged correct | Evidence found in the passages* |
|---|---|---|---|
| live | embedding search, 20 passages (the app's original default) | 55% | 57% |
| live40 | embedding search, 40 passages | 63% | 63% |
| live60 | embedding search, 60 passages | 68% | 73% |
| multi | multi-search, 40 passages | 73% | 78% |
| hybrid | keyword (BM25) plus embedding fusion, 20 passages | 55% | 43% |
| table | table-aware passages, keyword plus embedding, 20,000-character budget | 52% | 45% |
| wide | hybrid, 60 passages | 63% | 65% |
| oracle | the benchmark's own evidence page, no retrieval (ceiling for the answering step) | 78% | 100% |

\* Share of questions where at least 80% of the evidence's numbers appear in the retrieved text.

Reading it honestly: this is one run of 60 questions at temperature 0.1, so a single arm's accuracy is uncertain by roughly 13 points either way and differences of two or three questions are noise. The larger gaps (20 to 60 passages, and plain search to multi-search at the same 40 passages) are bigger than that but still come from a small sample. Keyword fusion and table-aware passages did not help here. Giving the model more passages helped, and splitting the question into several searches helped more than adding passages. Questions that need logical reasoning over several numbers stayed near 60% in every arm that retrieved enough, so there the limit is the answering step, not retrieval. The filings were converted with a generic HTML-to-text step, not the app's own extractor, and FinanceBench filings may be familiar to the model.

## Install and run

Requirements: PHP 7.4 or newer (the staged code was only syntax-checked on PHP 8.5) with the curl, mbstring, dom, libxml and json extensions; `pdftotext` (poppler-utils) is used for PDF exhibits when present.

```
cp .env.example .env        # then edit it (see Configuration)
php -S 127.0.0.1:8080       # quick local try-out; open http://127.0.0.1:8080/index.php
```

Any PHP-capable web server works. The `.env` file, the data directory and the index directory can be moved with `SECRAG_ENV_FILE`, `SECRAG_DATA_DIR` and `SECRAG_INDEX_DIR`. The PHP user must be able to write to the data and index directories.

**Why PHP?** PHP is used for internal reasons, not because it is the best fit for this job. The retrieval logic (chunk, embed, cosine search, optional multi-search) is small and ports easily; `eval/rag_eval.py` is a Python version of the same pipeline.

## Configuration

Everything is set in `.env` (or the real environment). See `.env.example` for the full list.

| Setting | Meaning |
|---|---|
| `SEC_USER_AGENT` | Required. The SEC requires automated clients to identify themselves, for example `Your Name your.email@example.com`. The app refuses to download anything without it. |
| `LLM_BASE_URL`, `LLM_API_KEY`, `LLM_MODEL` | Any OpenAI-compatible chat completions endpoint (`LLM_BASE_URL` ends before `/chat/completions`). The reply is read from `choices[0].message.content` or `content[0].text`. |
| `EMBED_MODEL`, `EMBED_BASE_URL`, `EMBED_API_KEY` | Any OpenAI-compatible embeddings endpoint. Base URL and key default to the chat ones. |
| `SEC_PROXY`, `LLM_PROXY` | Optional proxies for downloads from sec.gov and for the model API. |
| `VISION_API_URL` (and `VISION_API_KEY`, `VISION_MODEL`, `VISION_EXTRA_HEADER`) | Optional image reading in exhibits; the feature is off when `VISION_API_URL` is unset. The endpoint must take a Messages-style request with a base64 image block (format in `.env.example`). |
| `COST_PER_INPUT_TOKEN`, `COST_PER_OUTPUT_TOKEN` | Rates for the on-screen cost estimate (rough: 4 characters per token). |

Changing the embedding model invalidates cached indexes: delete the files in `index/` so passages and questions are embedded by the same model. Newer OpenAI models that reject `max_tokens` need a one-line change in `LLMClient::chat()` (`max_completion_tokens`).

Usage limits (questions per session, cost, passages per query, cache size and so on) are in `config.php`.

## Running the evaluation

```
cd eval
pip install -r requirements.txt
cp .env.example .env                       # same model settings as the app, plus SEC_USER_AGENT
```

1. Download the FinanceBench open sample (`financebench_open_source.jsonl`, from the benchmark's public repository, `patronus-ai/financebench`) into `eval/financebench/`. It is not included here.
2. `python get_filings.py` downloads the 15 filings from EDGAR (a few requests per filing, spaced out) and checks each one contains the benchmark's evidence.
3. `python rag_eval.py embed`, then `python rag_eval.py run` (resumable; answers and verdicts are cached in `eval/cache/`), then `python rag_eval.py report`.

A full run is about 480 answer and 480 judge calls plus the embeddings.

## Known limitations

- The "Force include keywords" box in the Q&A options is not connected to the backend; the keywords are sent but not used for retrieval.
- Batch mode and pre-processing use plain embedding search, not multi-search.
- Passages are word-based and cut tables apart; table-aware passages did not help in the evaluation, but the sample is small.
- Embedding search runs in PHP over a JSON file, which is fine for a few thousand passages and slow for much larger sets. Loading a very large index needs a high `memory_limit`.
- Filing text extraction is heuristic; image-only exhibits are only read when the vision option is configured.
- Cost figures are estimates.
- Not financial advice; check answers against the filings.

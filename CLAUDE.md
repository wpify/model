# CLAUDE.md

## Documentation

User documentation lives in `docs/` (index: `docs/README.md`; flat agent index with one-line descriptions: `llms.txt`). The glossary in `CONTEXT.md` defines the terminology both code and docs must use. When writing code that *uses* this library (examples, tests, consuming projects), treat `docs/` as the source of truth for conventions — start from `llms.txt`.

**Docs-sync rule (hard requirement):** any change under `src/` that alters behavior, signatures, properties, attributes, defaults, or error messages requires updating the documentation pages mapped to the changed files in `docs/agents/docs-map.md` — in the same commit. New source files and new docs pages get a row added to that map. If a `src/` change genuinely affects no docs (pure internal refactor), state that explicitly when finishing. A Stop hook enforces this check.

## Agent skills

### Issue tracker

Issues live in this repo's GitHub Issues (github.com/wpify/model), managed via the `gh` CLI. See `docs/agents/issue-tracker.md`.

### Triage labels

Default label vocabulary: `needs-triage`, `needs-info`, `ready-for-agent`, `ready-for-human`, `wontfix`. See `docs/agents/triage-labels.md`.

### Domain docs

Single-context: one `CONTEXT.md` and `docs/adr/` at the repo root. See `docs/agents/domain.md`.

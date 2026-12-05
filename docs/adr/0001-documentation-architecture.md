# 0001 — Documentation architecture

Date: 2026-07-26
Status: accepted

## Context

The library was documented by a single 387-line README that had drifted from the code (wrong `get_repository()` semantics, a `post_types()` example missing its `return`, listed attributes that don't match `src/Attributes/`). The library's real surface — 40+ classes, 17 attributes, a 727-line `CustomTableRepository` — outgrew one file. Audiences are public WordPress developers *and* AI coding agents, which copy examples verbatim and pattern-match page structure.

Research on Laravel Eloquent, Doctrine ORM, Timber/Meta Box/Pods, and Prisma/Drizzle docs converged on: rigid stamped templates per similar entity, "1–3 sentences of prose then one code block", zero-config quickstart, showing the underlying platform consequence of each call, documenting shared behavior once, and never listing a class without an example.

## Decision

- Docs live as a plain markdown tree under `docs/`, browsable on GitHub, no build tooling. The README is a slim pitch + quickstart + map.
- Structure is Diátaxis-lite: `getting-started/` (tutorial), `guides/` (task recipes), `reference/` (stamped per-class/family pages), `concepts/` (architecture, property resolution, persistence semantics).
- Reference pages are agent-written from source, not docblock-generated; shared repository behavior is documented once in `reference/repository.md`, family pages document deltas only.
- Sharp edges are documented in place with GitHub alert callouts; behavior that looks buggy is documented as current reality ("Known limitation").
- AI-facing artifacts: root `llms.txt` (annotated, task-grouped page index), self-contained pages with stable heading schemas, `CONTEXT.md` glossary as ubiquitous language.
- Docs-sync enforcement: `docs/agents/docs-map.md` maps source files to affected pages; the repo `CLAUDE.md` requires a docs check for any `src/` change; a Stop hook in `.claude/settings.json` blocks a coding session that modified `src/**/*.php` without touching docs.

## Consequences

- Docs must be updated in the same session/commit as behavior changes — the hook makes forgetting loud. The docs map is itself a maintained artifact.
- No generated reference means signatures can drift silently if the sync rule is bypassed; the map + hook are the mitigation.
- Page count (~30) is the tradeoff for lookup-sized, agent-friendly pages over monoliths.

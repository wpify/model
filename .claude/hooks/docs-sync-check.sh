#!/bin/bash
# Stop hook: block finishing a session that changed src/ but no documentation.
# See docs/agents/docs-map.md for which pages each source file affects.

input=$(cat)

# Prevent an infinite block loop: if we already blocked once this stop, let it through.
if echo "$input" | grep -q '"stop_hook_active":true'; then
  exit 0
fi

cd "$(dirname "$0")/../.." || exit 0

changed=$(git status --porcelain 2>/dev/null | awk '{print $NF}')
src_changed=$(echo "$changed" | grep -c '^src/.*\.php$')
docs_changed=$(echo "$changed" | grep -cE '^(docs/|README\.md|llms\.txt|CONTEXT\.md)')

if [ "$src_changed" -gt 0 ] && [ "$docs_changed" -eq 0 ]; then
  echo "Docs sync check: this session has uncommitted changes under src/ but none under docs/, README.md, or llms.txt. Consult docs/agents/docs-map.md for the pages affected by the changed files and update them, or state explicitly in your reply why no documentation is affected (e.g. pure refactor with no behavior/signature change). Then finish." >&2
  exit 2
fi

exit 0

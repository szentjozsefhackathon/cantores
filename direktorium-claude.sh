#!/usr/bin/env bash
# Split a Direktórium markdown (from marker-pdf.sh) into days with Claude Code,
# on this machine and on the Claude subscription instead of the paid API.
#
# Usage: ./direktorium-claude.sh <markdown> <year> [start_page=28] [end_page]
#
# Environment:
#   MODEL          Claude Code model alias (default: sonnet; haiku is cheaper on quota)
#   JOBS           parallel claude calls (default: 3)
#   APP_CONTAINER  the app container running artisan (default: creshu-app-1)
#
# Writes storage/app/direktorium/offline/<year>/entries.json; upload it on the
# admin Direktórium page ("Bejegyzések importálása").
#
# Re-running is cheap: batches that already have a valid answer are skipped, so
# after an interruption or a failed batch just run the same command again. To
# redo a batch, delete its .response.txt file.

set -euo pipefail

if [[ $# -lt 2 ]]; then
    echo "Usage: $0 <markdown> <year> [start_page=28] [end_page]" >&2
    exit 1
fi

MARKDOWN=$(realpath "$1")
YEAR=$2
START=${3:-28}
END=${4:-}

export MODEL=${MODEL:-sonnet}
JOBS=${JOBS:-3}
APP_CONTAINER=${APP_CONTAINER:-creshu-app-1}

ROOT=$(cd "$(dirname "$0")" && pwd)
RELATIVE_DIR="storage/app/direktorium/offline/$YEAR"
export WORK_DIR="$ROOT/$RELATIVE_DIR"
mkdir -p "$WORK_DIR"

if [[ "$MARKDOWN" != "$WORK_DIR/source.md" ]]; then
    cp "$MARKDOWN" "$WORK_DIR/source.md"
fi

docker exec "$APP_CONTAINER" php artisan direktorium:prepare \
    "$RELATIVE_DIR/source.md" "$YEAR" --start="$START" ${END:+--end="$END"}

# Claude runs from an empty directory so it does not pick up this project's CLAUDE.md.
export EMPTY_DIR=$(mktemp -d)
trap 'rm -rf "$EMPTY_DIR"' EXIT

has_json_array() {
    python3 -I -c '
import json, re, sys
text = open(sys.argv[1], encoding="utf-8").read()
m = re.search(r"```json\s*([\s\S]*?)\s*```", text, re.I) or re.search(r"(\[[\s\S]*\])", text)
sys.exit(0 if m and isinstance(json.loads(m.group(1)), list) else 1)
' "$1" 2>/dev/null
}
export -f has_json_array

run_batch() {
    local name=$1
    local prompt="$WORK_DIR/$name.prompt.txt"
    local response="$WORK_DIR/$name.response.txt"

    if [[ -s "$response" ]] && has_json_array "$response"; then
        echo "  $name: kész (kihagyva)"
        return 0
    fi

    for attempt in 1 2; do
        if (cd "$EMPTY_DIR" && claude -p \
                --model "$MODEL" \
                --tools "" \
                --strict-mcp-config \
                --no-session-persistence \
                --output-format text) < "$prompt" > "$response.tmp" \
            && has_json_array "$response.tmp"; then
            mv "$response.tmp" "$response"
            echo "  $name: ok"
            return 0
        fi
        echo "  $name: hibás válasz ($attempt. próba)" >&2
    done

    mv "$response.tmp" "$WORK_DIR/$name.invalid.txt" 2>/dev/null || true
    return 1
}
export -f run_batch

BATCHES=$(python3 -I -c 'import json, sys; print("\n".join(json.load(open(sys.argv[1]))["batches"]))' "$WORK_DIR/manifest.json")

echo "Claude Code ($MODEL), $JOBS párhuzamos hívás:"
STATUS=0
printf '%s\n' "$BATCHES" | xargs -P "$JOBS" -I{} bash -c 'run_batch "$1"' _ {} || STATUS=$?

if [[ $STATUS -ne 0 ]]; then
    echo "Néhány batch nem sikerült (lásd *.invalid.txt itt: $WORK_DIR). Futtasd újra ugyanezt a parancsot." >&2
    exit 1
fi

docker exec "$APP_CONTAINER" php artisan direktorium:assemble "$RELATIVE_DIR"

echo "Töltsd fel: $WORK_DIR/entries.json"

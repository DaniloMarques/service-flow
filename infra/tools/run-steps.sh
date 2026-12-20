#!/bin/sh
# Runs make targets in order, stops at the first failure and prints a summary with the time of each step.
# Usage: run-steps.sh "<title>" target [target...]
# The output of the running step is kept in one small temporary log (overwritten by each step) so that the last result
# lines (tests, assertions) can go in the summary.
set -u

title=$1
shift
log=$(mktemp)
status=$(mktemp)
summary=""
failed=""
start_all=$(date +%s)

for target in "$@"; do
  echo ""
  echo "===== [$title] make $target ====="
  start=$(date +%s)
  # The exit status of make is kept through a file because of the pipe into tee
  { make "$target" 2>&1; echo $? > "$status"; } | tee "$log"
  rc=$(cat "$status")
  secs=$(($(date +%s) - start))
  # Pest and Vitest color their result lines: the escape codes are removed first, or the patterns below never match
  esc=$(printf '\033')
  detail=$(tr '\r' '\n' < "$log" | sed "s/${esc}\[[0-9;]*[A-Za-z]//g" | grep -E 'Tests: |Test Files +[0-9]+ passed|Tests +[0-9]+ passed|^# (pass|fail) |^ℹ (pass|fail) |examples|valid OpenAPI|long dash|anchors|\[OK\]|✓ Generating static pages|PASS +[0-9]+ files' | tail -n 3 | tr '\n' ' ' | sed 's/  */ /g')
  if [ "$rc" -eq 0 ]; then
    summary="$summary$(printf '%-18s ok      %5ss  %s' "$target" "$secs" "$detail")
"
  else
    summary="$summary$(printf '%-18s FAILED  %5ss  (exit %s)' "$target" "$secs" "$rc")
"
    failed=$target
    break
  fi
done

total=$(($(date +%s) - start_all))
echo ""
echo "===== [$title] summary ====="
printf '%s' "$summary"
if [ -n "$failed" ]; then
  echo "Stopped at the first failure: make $failed (total ${total}s). Steps after it did not run."
  exit 1
fi
echo "All steps passed (total ${total}s)."

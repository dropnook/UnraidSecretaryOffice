#!/bin/bash
# Cell B41 of matrix.md (batch E), IN-DOWNGRADE: the release before the newest installed over today's data folder («an
# older on a newer's», CLAUDE.md «Updates»). The older office starts and reads tolerantly: nothing of the data folder
# goes (cell nothing-gone: its files by name), nothing saved changes (INV-SETTINGS), the marker says it was a downgrade
# and keeps as done exactly the steps the older office knows (cell marker: a step only the newer one has leaves the
# list and runs again when it comes back — officeMigrate(), tests/run.php «migrate: back again»; 1.94.1 was the first
# release with a new step since this cell exists), and «Look at the server again» on the older office lists no change
# (INV-REPLAN). The undo puts the release back exactly. Pre-release (~5 min).
. "$(dirname "$0")/lib.sh"
scenario_begin office-in-downgrade-replan
needs any
cell() { local n=$1 ok=$2; shift 2; _row cell "$n" "$( ((ok)) && echo green || echo red)" "$*"; say "cell $n: $( ((ok)) && echo ok || echo RED) — $*"; }
cur=$(_st_office_version)
# a desk the scenario before let go is cleared away at the Team Lead's next tick, its page state (<id>.json, a cache every start writes again)
# at a start too: the clearing waited out, that file of a desk let go no loss
for ((i = 0; i < 45; i++)); do
    [[ -n $(find "$D/office" -maxdepth 1 -name 'letgo-*.json' -newermt '-45 seconds' 2>/dev/null) ]] || break
    sleep 1
done
cache=$(jq -r --slurpfile s "$D/office/staff.json" -n '[inputs | input_filename | sub(".*/letgo-"; "") | sub("\\.json$"; "") | select(. as $d | $s[0].hired | has($d) | not)] | join("|")' \
    "$D"/office/letgo-*.json 2>/dev/null)
find "$D" -path "$D/mailbox" -prune -o -type f -printf '%P\n' 2>/dev/null | LC_ALL=C sort >"$KEEP/data-before.txt"
m0=$(jq -c '.done' "$D/office.json" 2>/dev/null)
snap_before
agent_log_mark down
state IN-DOWNGRADE previous
say "after the downgrade: $(_of_versions)"
[[ $(_st_office_version) != "$cur" ]] && cell older 1 "office $(_st_office_version) on the data folder of $cur" || cell older 0 "still $cur"
agent_wait 120
find "$D" -path "$D/mailbox" -prune -o -type f -printf '%P\n' 2>/dev/null | LC_ALL=C sort >"$KEEP/data-after.txt"
gone=$(comm -23 "$KEEP/data-before.txt" "$KEEP/data-after.txt" | grep -v '^agent\.\|\.lock$' | grep -vE "^(${cache:--})\.json$" | head -5)
[[ -z $gone ]] && cell nothing-gone 1 "every file of the data folder still there" || cell nothing-gone 0 "gone after the downgrade: ${gone//$'\n'/ }"
d=$(agent_log_since down | grep -m1 'downgrade')
m1=$(jq -c '.done' "$D/office.json" 2>/dev/null)
# the steps the older office knows: its own table (the installed one's migrate.php), in the marker's order
known=$(grep -o "\['id' => '[a-z0-9-]*'" "$P/agent/lib/migrate.php" 2>/dev/null | sed "s/.*=> '//; s/'$//" | jq -R . | jq -sc .)
want=$(jq -c --argjson k "${known:-[]}" 'map(select(. as $i | $k | index($i) != null))' <<<"${m0:-[]}" 2>/dev/null)
left=$(jq -r --argjson k "${known:-[]}" 'map(select(. as $i | $k | index($i) == null)) | join(" ")' <<<"${m0:-[]}" 2>/dev/null)
[[ -n $d && -n $known && $known != '[]' && -n $want && $m1 == "$want" ]] \
    && cell marker 1 "${d:0:200} — done: the $(jq length <<<"$m1") steps it knows${left:+, for the newer office again: $left}" \
    || cell marker 0 "the log: ${d:-no «downgrade» line}; steps done $m0 → $m1, awaited $want (the older office knows ${known:-nothing read})"
flow BK-REPLAN
allow INV-AGENT "the downgrade installs the older office: its agent is another one by design (states-install.sh plugin_install)"
check standard
scenario_end

#!/bin/bash
# Cell O2 of matrix.md (batch E): the plugin manager's «Remove» while the office works — this tree's remove (its .plg
# built and installed first: plugin_install O2 worktree; the installed release's remove is not the code under test).
# During a backup run and during Mr. Restori's drill the remove is refused and nothing goes (the plugin's remove script:
# «The office is busy right now … Nothing was removed» — cells refused-backup, refused-drill: the plugin, its code and
# the agent still there, the run and the drill end as they would). Once idle, remove and install again
# (OF-REMOVE-REINSTALL): since 1.99.7 the remove leaves nothing of the office — no cron line, no waiting at job, no flash
# folder, nothing of the office's in the data folder, backups and snapshots still there — and the install starts a fresh
# office (no schedules, no settings, nobody hired); the flow puts the office of before back and waits for its schedules.
# The partner lines go from root's authorized_keys — every other line byte for byte (cell partner-lines, read from the
# flow's note taken right after the remove: a throwaway key with the comment uso-partner:00e0e0e0 put there first). The
# office kept first and put back by the undo (states-install.sh office_keep / office_back; every remove through
# office_remove: the harness's own flash files kept aside). Pre-release (~12 min).
. "$(dirname "$0")/lib.sh"
scenario_begin office-of-remove-reinstall-running
needs any
cell() { local n=$1 ok=$2; shift 2; _row cell "$n" "$( ((ok)) && echo green || echo red)" "$*"; say "cell $n: $( ((ok)) && echo ok || echo RED) — $*"; }
KEYS=/boot/config/ssh/root/authorized_keys
installed() { [[ -f /var/log/plugins/unraid-secretary-office.plg && -f $P/agent/agent.php && -f $P/backup/backup.sh ]]; }
undo_push office_back O2
plugin_install O2 worktree || _row state plugin_install red "this tree's .plg could not be installed"
# a partner line as the door writes one (a throwaway key — nobody holds its private half after the scenario)
mkdir -p "$KEEP/key" && ssh-keygen -q -t ed25519 -N '' -C uso-wip-e -f "$KEEP/key/k" >/dev/null 2>&1
[[ -s $KEYS && -n $(tail -c 1 "$KEYS") ]] && printf '\n' >>"$KEYS"     # its last line ended (Unraid's file may end without one)
# every line that isn't the office's: the remove takes all of its uso-partner:/uso-ticket: lines by design — a real
# pairing's too (Tower's with USOPartner; pt_ok/the undo put it back) — the rest must stay byte for byte
nonoffice() { grep -v ' uso-partner:\| uso-ticket:' "$KEYS" 2>/dev/null | md5sum; }
others=$(nonoffice)
printf '%s uso-partner:00e0e0e0\n' "$(cut -d' ' -f1,2 "$KEEP/key/k.pub")" >>"$KEYS"
rm -rf "$KEEP/key"
nc_data_closed
snap_before
pid0=$(_agent_field .pid)
# 1. a backup run at work
minute_wait
if ask backup.start '{"mode":"backup"}' >/dev/null && wait_for 120 "the backup run to be at work" lock_held "$UB/state/lock"; then
    office_remove _of_run 'plugin remove unraid-secretary-office.plg'
    installed && lock_held "$UB/state/lock" && cell refused-backup 1 "refused during the run: $(grep -m1 'busy' "$(_of_last_log)" 2>/dev/null)" \
        || cell refused-backup 0 "the remove during a run: plugin $(installed && echo there || echo GONE), run $(lock_held "$UB/state/lock" && echo at work || echo ended) — $(tail -2 "$(_of_last_log)" 2>/dev/null | tr '\n' ' ')"
    wait_backup 1800
    say "the run: $(jq -c '{run, result}' "$UB/state/status.json")"
else
    cell refused-backup 0 "no backup run at work to try it on"
fi
# 2. a drill at work (the page's «Practise now»: plan, then start with its stamp and token)
if ask restore.drill_plan '{}' 300 >/dev/null && [[ $(ask_last '(.preview.blockers // []) | length') == 0 ]]; then
    t0=$(_sc_now)
    ask restore.drill_start "$(ask_last '{stamp: .preview.stamp, token: .preview.token}')" 300 >/dev/null
    if wait_for 120 "the drill to be at work" pgrep -f '[a]gent\.php job restore-drill'; then
        office_remove _of_run 'plugin remove unraid-secretary-office.plg'
        installed && pgrep -f '[a]gent\.php job restore-drill' >/dev/null && cell refused-drill 1 "refused during the drill" \
            || cell refused-drill 0 "the remove during a drill: plugin $(installed && echo there || echo GONE) — $(tail -2 "$(_of_last_log)" 2>/dev/null | tr '\n' ' ')"
    else
        cell refused-drill 0 "no drill at work to try it on"
    fi
    wait_drill 1800
else
    cell refused-drill 0 "the drill could not start: $(ask_last '[.preview.blockers[]?.key] | join(",") // .error.key')"
fi
installed && [[ $(_agent_field .pid) == "$pid0" ]] && say "the agent the same (pid $pid0)"
# 3. idle: remove and install again — nothing of the office left, then a fresh office; the partner line goes with the
# remove, every other line stays (as the flow saw them right after the remove — it puts the office of before back)
flow OF-REMOVE-REINSTALL
rm_note=$(jq -sc 'map(select(.what == "removed")) | last | .data // empty' "$KEEP/flows.jsonl" 2>/dev/null)
if [[ -z $rm_note ]]; then
    cell partner-lines 0 "no note of the flow after the remove (did the remove run?)"
elif [[ $(jq -r .partner_lines <<<"$rm_note") != 0 ]]; then
    cell partner-lines 0 "$(jq -r .partner_lines <<<"$rm_note") partner line(s) still in $KEYS after the remove"
else
    [[ $(jq -r .others <<<"$rm_note") == "${others%% *}" ]] && cell partner-lines 1 "the partner line gone, every line not the office's byte for byte" \
        || cell partner-lines 0 "the partner line gone, but the other lines changed"
fi
# the flow put the office of before back — the keys file with it, the throwaway line too: out again as the remove took it
# and the Team Lead looks again (the put-back agent's first look saw it: «a partnership 00e0e0e0, from ?» on his page)
if [[ ! -L $KEYS ]] && grep -q ' uso-partner:00e0e0e0$' "$KEYS"; then
    sed -i '/ uso-partner:00e0e0e0$/d' "$KEYS"
    ask caretaker.refresh '{}' 120 >/dev/null
fi
check standard
scenario_end

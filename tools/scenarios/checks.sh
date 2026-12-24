#!/bin/bash
# tools/scenarios/checks.sh — the invariants of resilienz/invarianten.md that wave 1 left «pending (H5)» (H5, wave 1b).
# Sourced by lib.sh after flows.sh; each check_inv_<id> prints one line and returns 0 green · 1 red · 2 pending ·
# 3 not applicable (lib.sh's contract). Added to lib.sh's standard set (CHECK_STANDARD) — those that don't apply say
# n/a: INV-SETUP-MSGS INV-STOPPED-KEEPS INV-NC-MAINT-OFF INV-MOUNTS-GONE INV-NO-MNT-OPEN INV-COMPARE
# INV-MIGRATE-IDEMPOTENT. The final set (INV-BACKUP-AFTER, INV-DRILL-GREEN) is lib.sh's.
#
# The page (INV-PAGE, INV-BUBBLE) is looked at by `bubble_look <label> [desk…]`: the desks' fresh looks (what opening
# the page asks), the real facts of the server at that moment (bubble_facts → facts.json), the data folder's state files
# copied (the page is built from them on the Mac: page.mjs), and the rules of bubble-rules.tsv judged —
#   * every rule whose condition is false → the page must not show that line (queue_mac … page_text … not <keys>) — a
#     greeting too: page.mjs draws the page once per greeting (Math.random pinned), whatever the desk could pick;
#   * INV-PAGE: the page's text clean (queue_mac … page_clean: no raw key, undefined, NaN, «{n}», script name, «0 of 0» …)
#   * the scenario's expect_bubble / expect_no_text (want / not).
# Flows call bubble_look while a run is at work; INV-PAGE/INV-BUBBLE take a last look after the flow. On the VM alone
# (no Mac) the page part stays «pending (mac)»; run.sh completes it.
#
# expect_changes (INV-REPLAN): the change keys the replan may list besides the base's known ones
# (base/<host>/plan-changes.known) — as plan-changes.mjs prints them (`docker|known`, `app|EmbyServer|mode`), a trailing
# `*` matches the rest (`app|EmbyServer|*`).

CHECK_STANDARD+=(INV-SETUP-MSGS INV-STOPPED-KEEPS INV-NC-MAINT-OFF INV-MOUNTS-GONE INV-NO-MNT-OPEN INV-COMPARE INV-MIGRATE-IDEMPOTENT)
BUBBLE_RULES=$SC_DIR/bubble-rules.tsv
PAGE_LANGS=${PAGE_LANGS:-de,en}

_ck_json() { jq -cn "$@"; }
_ck_hired() { jq -r '.hired // {} | keys[]' "$D/office/staff.json" 2>/dev/null; }
_ck_is_hired() { _ck_hired | grep -qx "$1"; }
_ck_cron_has() { cat "$OFFICE_FLASH"/*.cron 2>/dev/null | grep -v '^[[:space:]]*#' | grep -q "job\.sh $1\( \|$\)"; }

# ------------------------------------------------------------------------------------------------------------- facts
# The server as it is now, for the bubble rules — never through the office's own state files where the server can say
# it (a lock in /proc/locks, the containers' labels, the files on the disks), never a sleeping disk.
# her run card's live answer (moverelli.progress → its state: {time, running, real, stopping, progress, night, jack})
_ck_mv_state() { php "$SC_DIR/ask.php" --wait 20 --raw moverelli.progress '{}' 2>/dev/null | jq -c '.state // empty' 2>/dev/null; }
_ck_mv_progress() { _ck_mv_state | jq -c '.progress // null' 2>/dev/null; }
_ck_pools() { awk -F'"' '/^\[/{n=""} /^name=/{n=$2} /^type=/{if ($2=="Cache") print n}' "$DISKS_INI" 2>/dev/null; }
# a share's files on an awake array disk (prefer: what a run moves to the pool) — the first found
_ck_on_array() {
    local b
    for b in $(bases); do
        [[ $b =~ ^disk[0-9]+$ ]] || continue
        base_asleep "$b" && continue
        [[ -n $(find "/mnt/$b/$1" -type f -print -quit 2>/dev/null) ]] && return 0
    done
    return 1
}
_ck_on_pool() {
    local p=$1 s=$2
    base_asleep "$p" && return 1
    [[ -n $(find "/mnt/$p/$s" -type f -print -quit 2>/dev/null) ]]
}
_ck_share_use() { awk -v s="[\"$1\"]" '$0==s{f=1; next} /^\[/{f=0} f && /^useCache=/{gsub(/useCache=|"/,""); print; exit}' "$SHARES_INI" 2>/dev/null; }
_ck_share_pool() { awk -v s="[\"$1\"]" '$0==s{f=1; next} /^\[/{f=0} f && /^cachePool=/{gsub(/cachePool=|"/,""); print; exit}' "$SHARES_INI" 2>/dev/null; }

bubble_facts() {
    local bk_run=false bk_mode='' hist=0 last='' sched=false setup_run=false waiting=0 asleep_last=false
    local st=$UB/state/status.json
    # a run of the engine's: its lock held and backup.sh at work (a restore or the setup hold the same lock; backup.sh
    # --recover after an array start is no run) - as the office counts it (backupLockHolder()): a run's last seconds
    # too, its result written while it still holds the lock and tidies up (1.97.0's release on Tower: the page said
    # «running», the facts didn't - status.json was no longer «running»). Its mode from its holder note, else status.json
    if lock_held "$UB/state/lock" && pgrep -af "$P/backup/backup\.sh" 2>/dev/null | grep -qv -- '--recover'; then
        bk_run=true
        bk_mode=$(jq -r 'if ((.pid // 0) | type) == "number" and .pid > 1 then (.mode // "") else "" end' "$UB/state/lock-holder.json" 2>/dev/null)
        [[ -n $bk_mode ]] || bk_mode=$(jq -r '.mode // ""' "$st" 2>/dev/null)
    fi
    [[ -f $UB/state/history.jsonl ]] && hist=$(grep -c . "$UB/state/history.jsonl")
    last=$(tail -1 "$UB/state/history.jsonl" 2>/dev/null | jq -r '.result // ""' 2>/dev/null)
    [[ $bk_run == false ]] && [[ $(jq -r '.mode // ""' "$st" 2>/dev/null) =~ ^(backup|nokopia)$ ]] && last=$(jq -r '.result // ""' "$st")
    # status.json «running» with nobody at work: killed hard (a power cut, kill -9) — the office reads it failed /
    # interrupted (agent/desks/backup.php backupScan), its bubble «didn't finish» (batch D, B11 on USOTest4)
    [[ $bk_run == false && $last == running ]] && last=failed
    _ck_cron_has backup && sched=true
    _setup_done || setup_run=true
    waiting=$(jq '[.. | objects | select(has("folder"))] | length' "$UB/state/new-local.json" 2>/dev/null || echo 0)
    # and what the agent's backupWaiting() adds: new apps (a compose project or a single container, none of its containers
    # in [docker] known; Kopia's own container left out - only once known lists any) and VMs without a [vm "<name>"] section
    local ini=$UB/settings.ini known kopia_ct newapps=0 newvms=0
    if [[ -f $ini ]]; then
        known=$(_ini_flat "$ini" | sed -n 's/^docker|known=//p')
        kopia_ct=$(_ini_flat "$ini" | sed -n 's/^kopia|container=//p' | head -1)
        if [[ -n $known ]] && has docker; then
            newapps=$(docker ps -a --format '{{.Names}}\t{{.Label "com.docker.compose.project"}}' 2>/dev/null |
                awk -F'\t' -v k="$known" -v kc="$kopia_ct" 'BEGIN{n=split(k,a,"\n"); for(i=1;i<=n;i++) K[a[i]]=1}
                    $1!="" && $1!=kc {app=($2!=""?$2:$1); if(!(app in seen)){seen[app]=1; new[app]=1} if($1 in K) new[app]=0}
                    END{c=0; for(x in new) c+=new[x]; print c}')
        fi
        if has vm; then
            newvms=$(virsh list --all --name 2>/dev/null | grep -v '^$' | while IFS= read -r v; do
                _ini_flat "$ini" | grep -q "^vm|$v|" || echo "$v"; done | grep -c .)
        fi
    fi
    waiting=$(( ${waiting:-0} + ${newapps:-0} + ${newvms:-0} ))
    [[ $(jq -r 'if .asleep == null then "no" else "yes" end' "$st" 2>/dev/null) == yes ]] && asleep_last=true

    # Mr. Restori: packages on the place (folders with a manifest), a restore job or a drill running
    local pk=0 rs_run=false drill_run=false place_asleep=false share
    if [[ -n $PLACE ]]; then
        share=${PLACE#/mnt/user/}; share=${share%%/*}
        if share_asleep "$share"; then place_asleep=true
        else pk=$(find "$PLACE/apps" "$PLACE/vms" -mindepth 2 -maxdepth 2 -name manifest.json 2>/dev/null | wc -l); fi
    fi
    pgrep -f '[a]gent\.php job restore [0-9A-Za-z]' >/dev/null && rs_run=true
    pgrep -f '[a]gent\.php job restore-drill' >/dev/null && drill_run=true

    # Ms. Moverelli: her run at work, where it moves to (her live progress names the file's way; a prefer share with
    # files left on the array = moves to a pool), another mover on schedule, her cron line
    local mv_conf=false mv_run=false to_pool=false to_array=false others=false mv_sched=false prog s use pool
    [[ -f $D/moverelli/smart_mover.ini ]] && mv_conf=true
    if _mv_at_work 2>/dev/null || [[ $(jq -r '.phase // ""' "$D/moverelli/night.json" 2>/dev/null) =~ ^(check|free|recheck|fill|tell)$ ]]; then
        mv_run=true
        prog=$(_ck_mv_progress)
        printf '%s\n' "${prog:-null}" >"$KEEP/.mv-progress.json"
        local to
        to=$(jq -r '.to // .dest // empty' <<<"${prog:-null}" 2>/dev/null)
        if [[ -n $to ]]; then
            if _ck_pools | grep -qx "$to"; then to_pool=true; else to_array=true; fi
        fi
        for s in $(awk -F'"' '/^\[/{gsub(/^\["|"\]$/,""); n=$0} /^useCache=/{print n "\t" $2}' "$SHARES_INI" 2>/dev/null | awk -F'\t' '$2=="prefer"{print $1}'); do
            _ck_on_array "$s" && to_pool=true
            # a prefer share in the run's plan still to come or at work (its files may be moved already — the run's
            # way is array → pool all the same while it lasts)
            jq -e --arg s "$s" '((.plan // []) | index($s)) != null and ((.shares // []) | map(.share) | index($s)) == null' <<<"${prog:-null}" >/dev/null 2>&1 && to_pool=true
        done
        for s in $(awk -F'"' '/^\[/{gsub(/^\["|"\]$/,""); n=$0} /^useCache=/{print n "\t" $2}' "$SHARES_INI" 2>/dev/null | awk -F'\t' '$2=="yes"{print $1}'); do
            pool=$(_ck_share_pool "$s")
            [[ -n $pool ]] && _ck_on_pool "$pool" "$s" && to_array=true
        done
    fi
    [[ -n $(tr -d '\r' </boot/config/share.cfg 2>/dev/null | sed -n 's/^shareMoverSchedule="\(.*\)"$/\1/p') ]] && others=true
    [[ -d /boot/config/plugins/ca.mover.tuning ]] && others=true
    # a mover of someone else's on schedule (a User Script calling Unraid's mover — her state's others.movers): the page
    # says «only dry runs» for it too (public/desks/moverelli/desk.js otherMovers(); batch F, M18 on Tower)
    # (her state's key is `foreign` — desk.js foreign().movers, .tuning.active; `others` was its first name, read too)
    jq -e '((.foreign.movers // .others.movers // []) | length) > 0 or (.foreign.tuning.active // false)' "$D/moverelli.json" >/dev/null 2>&1 && others=true
    _ck_cron_has moverelli && mv_sched=true

    # Ms. Dustdevil: containers that show a question mark (no icon label — what Unraid's Docker page shows), Compose
    # Manager stacks without a usable icon_url (no Compose Manager: Unraid shows no stack, none can lack a picture)
    local nopic=0 stacknopic=0 dd=false
    if has docker; then
        nopic=$(docker ps -a --format '{{.Label "net.unraid.docker.icon"}}|{{.Names}}' 2>/dev/null | grep -c '^|')
        if [[ -d /boot/config/plugins/compose.manager/projects ]]; then
            local p
            for p in /boot/config/plugins/compose.manager/projects/*/; do
                [[ -d $p ]] || continue
                local u
                u=$(sed -n 's/^icon_url=//p' "$p/icon_url" 2>/dev/null; cat "$p/icon_url" 2>/dev/null)
                [[ -n ${u//[[:space:]]/} ]] || stacknopic=$((stacknopic + 1))
            done
        fi
    elif [[ $(tr -d '\r' </boot/config/docker.cfg 2>/dev/null | sed -n 's/^DOCKER_ENABLED="\(.*\)"$/\1/p') == yes ]]; then
        dd=true
    fi

    # Docker answers (the Consultant brings in containers only then)
    local dk=false
    has docker && dk=true

    # Ms. Snapshotini: snapshots mounted, disks asleep
    local mounted asleep
    mounted=$(grep -c ' /mnt/addons/UnraidSecretaryOffice/snapshots/' /proc/mounts)
    asleep=$(disks_asleep | grep -c .)

    jq -cn --argjson br "$bk_run" --arg bm "$bk_mode" --argjson hn "$hist" --arg lr "$last" --argjson bs "$sched" \
        --argjson su "$setup_run" --argjson wn "${waiting:-0}" --argjson al "$asleep_last" \
        --argjson pk "$pk" --argjson rr "$rs_run" --argjson dr "$drill_run" --argjson pa "$place_asleep" \
        --argjson mc "$mv_conf" --argjson mr "$mv_run" --argjson tp "$to_pool" --argjson ta "$to_array" --argjson mo "$others" \
        --argjson ms "$mv_sched" --argjson np "$nopic" --argjson sp "$stacknopic" --argjson dd "$dd" \
        --argjson sm "$mounted" --argjson sa "$asleep" --argjson dk "$dk" '{
        backup: {running: $br, mode: $bm, history_n: $hn, last_result: $lr, scheduled: $bs, setup_running: $su, waiting_n: $wn, asleep_last: $al},
        restore: {packages: $pk, running: $rr, drill_running: $dr, place_asleep: $pa},
        moverelli: {configured: $mc, running: $mr, to_pool: $tp, to_array: $ta, others_on: $mo, scheduled: $ms},
        cleanup: {without_picture: $np, stacks_without_picture: $sp, docker_down: $dd},
        snapshot: {mounted: $sm, asleep: $sa}, docker: {running: $dk}}'
}

# the lang keys of a desk matching a key or glob (bubble.running_* → each)
_ck_keys() {
    local desk=$1 glob=$2 f=$SC_TREE/public/desks/$1/lang/en.json
    [[ -f $f ]] || return 0
    jq -r 'keys[]' "$f" | while IFS= read -r k; do
        # shellcheck disable=SC2053
        [[ $k == $glob ]] && echo "$k"
    done
}

# the desks that have a page and are hired (the Team Lead always)
_ck_page_desks() {
    local d
    for d in caretaker $(_ck_hired); do
        [[ -f $SC_TREE/public/desks/$d/desk.js ]] && echo "$d"
    done | awk '!s[$0]++'
}

# bubble_look <label> [desk…]: one look at the bubbles, greetings and tiles (default: every hired desk with a page)
bubble_look() {
    local label=${1:-look} desks=("${@:2}") n dir facts d rule key cond why k ok notkeys
    [[ -n $SC_NAME ]] || { say "bubble_look: only inside a scenario"; return 1; }
    ((${#desks[@]})) || mapfile -t desks < <(_ck_page_desks)
    n=$(($(cat "$KEEP/.looks" 2>/dev/null || echo 0) + 1))
    echo "$n" >"$KEEP/.looks"
    dir=$KEEP/looks/$(printf %02d "$n")-$label
    mkdir -p "$dir/states/post"
    # the page's fresh look first (opening a desk asks <desk>.refresh) — straight through ask.php, not the scenario's ask.
    # The facts are read three times: before it, after it and after the state files are copied - a rule's line may show
    # when its condition held at any of them: a job that starts or ends within the look (a partner pull, a short run of
    # hers, a backup run's last seconds) may be in the copied state either way (R19 2026-10-22: «I'm restoring», right
    # when the state was written; batch F's M10; 2026-12-04 on test3: the run at work before the refresh, ended after
    # it). facts.json: the second read with «at work» from either of the first two (its mode with it)
    local facts0 facts2
    facts0=$(bubble_facts)
    for d in "${desks[@]}"; do
        [[ $d == caretaker ]] && continue
        php "$SC_DIR/ask.php" --wait 120 "$d.refresh" '{}' >/dev/null 2>&1
    done
    facts=$(bubble_facts)
    facts=$(jq -c --argjson a "$facts0" '(if (.backup.running | not) and ($a.backup.running // false) then .backup.mode = $a.backup.mode else . end)
        | .backup.running = (.backup.running or ($a.backup.running // false))
        | .moverelli.running = (.moverelli.running or ($a.moverelli.running // false))
        | .restore.running = (.restore.running or ($a.restore.running // false))
        | .restore.drill_running = (.restore.drill_running or ($a.restore.drill_running // false))' <<<"$facts" 2>/dev/null || printf '%s' "$facts")
    printf '%s\n' "$facts" >"$dir/facts.json"
    find "$D" -maxdepth 1 -type f -name '*.json' -exec cp -p {} "$dir/states/" \;
    [[ -d $SC_POST ]] && find "$SC_POST" -maxdepth 1 -type f -name '*.json' -exec cp -p {} "$dir/states/post/" \;
    facts2=$(bubble_facts)
    jq -cn --argjson a "$facts0" --argjson b "$facts" --argjson c "$facts2" '[$a, $b, $c]' >"$dir/facts-reads.json" 2>/dev/null \
        || printf '[%s]\n' "$facts" >"$dir/facts-reads.json"
    say "bubble_look $n ($label): ${desks[*]} — $(jq -c '{bk: .backup.running, mv: .moverelli.running, to_pool: .moverelli.to_pool, nopic: .cleanup.without_picture}' <<<"$facts")"
    # her run at work: the card's live answer saved for the page (the harness serves it as the part «progress»), and
    # the card's lines judged against the disks now (INV-PAGE: its percent, the file's way)
    if [[ " ${desks[*]} " == *" moverelli "* ]] && [[ $(jq -r .moverelli.running <<<"$facts") == true ]]; then
        _ck_tiles_moverelli "$label" "$dir"
    fi
    for d in "${desks[@]}"; do
        notkeys=()
        while IFS=$'\t' read -r rule key cond why; do
            [[ -z $rule || $rule == '#'* || $rule != "$d" ]] && continue
            # true at any of the look's reads (facts-reads.json); «error» only when it evaluates at none
            ok=$(jq -r "[.[] | try ($cond) catch \"error\"] | if any(. == true) then true elif all(. == \"error\") then \"error\" else false end" "$dir/facts-reads.json" 2>/dev/null)
            if [[ $ok == error || -z $ok ]]; then
                printf '%s\t%s\t%s\n' "$label" "$d.$key" "rule condition does not evaluate: $cond" >>"$KEEP/.bubble-red"
                continue
            fi
            [[ $ok == true ]] && continue
            # every key the page must not show now — a greeting too: page.mjs draws the page once per greeting
            # (Math.random pinned), so whatever the desk's own logic could pick is seen
            for k in $(_ck_keys "$d" "$key"); do notkeys+=("$d.$k"); done
        done <"$BUBBLE_RULES"
        queue_mac INV-PAGE page_clean "$d" "$dir/states" "$PAGE_LANGS"
        ((${#notkeys[@]})) && queue_mac INV-BUBBLE page_text "$d" "$dir/states" "$PAGE_LANGS" not "${notkeys[*]}"
    done
    # the scenario's own expectations (after the flow: the last look carries them)
    if [[ $label == final ]]; then
        local want=() nott=() x y
        while read -r x y; do [[ -n $y ]] && want+=("$x.$y"); done < <(sed 's/ / /' "$KEEP/.expect-bubble" 2>/dev/null)
        while read -r x y; do [[ -n $y ]] && nott+=("$x.$y"); done < <(cat "$KEEP/.expect-no-text" 2>/dev/null)
        for d in $(printf '%s\n' "${want[@]%%.*}" "${nott[@]%%.*}" | sort -u); do
            local w=() o=()
            for k in "${want[@]}"; do [[ ${k%%.*} == "$d" ]] && w+=("$k"); done
            for k in "${nott[@]}"; do [[ ${k%%.*} == "$d" ]] && o+=("$k"); done
            ((${#w[@]})) && queue_mac INV-BUBBLE page_text "$d" "$dir/states" "$PAGE_LANGS" want "${w[*]}"
            ((${#o[@]})) && queue_mac INV-BUBBLE page_text "$d" "$dir/states" "$PAGE_LANGS" not "${o[*]}"
        done
    fi
    return 0
}

# Ms. Moverelli's run card against the disks (a look while her run is at work): the percent as desk.js runCardData()
# computes it from her live answer (by bytes, the file in flight's .partial counted; else by files) against the bytes
# of the share in flight that really reached the other side since snap_before, the file in flight's .partial there
# counted the same way (a tracked share only) — more than 20 points apart is a finding; and «On its way: file — from → to» (to: her state's share entry, else «array») against
# where the share's files really go (prefer: its pool; yes: the array)
_ck_tiles_moverelli() {
    local label=$1 dir=$2 prog p share card real0 real1 to want use pool
    # the share in flight from a first reading, the disks, her answer, the disks again: the card is judged against what
    # was surely across before her answer and what was across after it (files move while we look)
    share=$(_ck_mv_progress | jq -r '.share // empty' 2>/dev/null)
    [[ -n $share && -s $KEEP/before/inventory/$share.tsv ]] && real0=$(_ck_moved_pct "$share" "$dir/inventory-$share-0.tsv")
    prog=$(_ck_mv_state)
    [[ -n $prog ]] || return 0
    printf '%s\n' "$prog" >"$dir/states/moverelli-progress.json"
    [[ -n $share && -s $KEEP/before/inventory/$share.tsv ]] && real1=$(_ck_moved_pct "$share" "$dir/inventory-$share-1.tsv")
    # less across than before her answer can't be: a file that got its real name between the two halves of the reading (the
    # finished ones, then the .partial ones) was in neither (23 Dec 2026: 99 %, then 0 %) — read once more
    [[ -n ${real0:-} && -n ${real1:-} ]] && ((${real1%% *} < ${real0%% *})) \
        && real1=$(_ck_moved_pct "$share" "$dir/inventory-$share-1.tsv")
    p=$(jq -c '.progress // empty' <<<"$prog")
    [[ -n $p && $p != null && $(jq -r '.share // empty' <<<"$p") == "$share" ]] || return 0
    # «across» as a part of what her run takes of the share (share_bytes: the files her rules move — a share's young
    # files stay: M8 2026-10-22, half of uso-yes 1 day old, the card 100 % and the disks «50 %»), else of all its bytes
    local sb; sb=$(jq -r '(.share_bytes // 0) | tonumber' <<<"$p" 2>/dev/null)
    real0=$(_ck_pct_of "${real0:-}" "$sb"); real1=$(_ck_pct_of "${real1:-}" "$sb")
    use=$(_ck_share_use "$share")
    pool=$(_ck_share_pool "$share")
    # what the card can show from her answer — desk.js's runCardData(): before the time left is known the bytes % (the
    # file in flight's .partial counted; the files % only while the share's bytes are unknown), once it is known the
    # share's time done, which lies between the files % and the bytes % (each part by its cost). The page's estimate
    # comes from its own readings, which this one answer can't tell: lo–hi spans both, the bytes % always inside
    local lo hi
    read -r lo hi < <(jq -r 'if (.phase // "look") != "share" then "" else
        ((.share_bytes // 0) | tonumber) as $b | ((.share_files // 0) | tonumber) as $f |
        (((.share_done_bytes // 0) | tonumber) + ((.file_bytes // 0) | tonumber)) as $db | ((.share_done_files // 0) | tonumber) as $df |
        [(if $b > 0 then ([100, (100 * $db / $b | floor)] | min) else empty end), (if $f > 0 then ([100, (100 * $df / $f | floor)] | min) else empty end)]
        | if length == 0 then "" else "\(min) \(max)" end end' <<<"$p")
    printf 'share=%s card=%s–%s disks-before=%s disks-after=%s\n' "$share" "${lo:-none}" "${hi:-}" "${real0:-?}" "${real1:-?}" >>"$dir/run-card.txt"
    if [[ -n ${lo:-} && -n ${real0:-} && -n ${real1:-} ]] && ((hi < real0 - 20 || lo > real1 + 20)); then
        printf '%s\t%s\t%s\n' "$label" "moverelli run card" "its numbers give ${lo}–${hi} % for $share while ${real0}–${real1} % of its bytes were across (before / after her answer)" >>"$KEEP/.page-red"
        say "INV-PAGE ($label): the run card can show ${lo}–${hi} % for $share, the disks ${real0}–${real1} %"
    fi
    if [[ -n $(jq -r '.file // empty' <<<"$p") ]]; then
        to=$(jq -r --arg s "$share" '[.shares[]? | select(.share == $s) | .to][0] // empty' "$dir/states/moverelli.json" 2>/dev/null)
        to=${to:-array}
        case $use in prefer) want=${pool:-cache} ;; yes) want=array ;; *) want='' ;; esac
        if [[ -n $want && $to != "$want" ]]; then
            printf '%s\t%s\t%s\n' "$label" "moverelli on its way" "«On its way … → $to» for $share, whose files go to $want" >>"$KEEP/.page-red"
            say "INV-PAGE ($label): the file's way says → $to, $share's files go to $want"
        fi
    fi
}
# _ck_pct_of «<done> <total>» <share_bytes>: the percent across of share_bytes when her answer has it, else of total
_ck_pct_of() {
    local d t; read -r d t <<<"$1"
    [[ -n $d && -n $t ]] || return 0
    (($2 > 0)) && t=$2
    ((t > 0)) && echo $((100 * d / t > 100 ? 100 : 100 * d / t))
}
# _ck_moved_pct <share> <file>: the share's inventory now (kept in file); «<done> <total>» — the bytes that were on the side
# her run takes from at snap_before (prefer: the array; yes: the pool) and are on the other side now — hers only: a
# file on Jack Streamer's list at snap_before or now is his (her run leaves it; his give-back in a joint run takes a
# film his look dropped from the list to the array — M7, 2026-10-20: «0 % on the card, 21 % across» was his film).
# The file in flight counts with what of its <rel>.partial on the other side is written, as her card counts it
# (moverelliInFlight(): st_blocks · 512, at most the file's size — its apparent size may be preallocated to the whole;
# BF3 2026-10-27: a 4 GiB file half written, the card 54 %, the disks «0 %»)
_ck_moved_pct() {
    local use b
    use=$(_ck_share_use "$1")
    inventory "$1" >"$2"
    awk -F'\t' -v pre="$use" -v sh="$1" 'function src(b) { return (pre == "prefer") ? (b ~ /^disk[0-9]+$/) : (b !~ /^disk[0-9]+$/) }
        FILENAME == ARGV[1] { p = $0; if (sub("^/mnt/[^/]+/" sh "/", "", p)) jack[p] = 1; next }
        FILENAME == ARGV[2] { if ($0 !~ /^#/ && src($5) && !($1 in jack)) { size[$1] = $2; total += $2 } next }
        FILENAME == ARGV[3] { if (($1 in size) && !src($3)) { w = 512 * $2; part[$1] = w < size[$1] ? w : size[$1] } next }
        ($0 !~ /^#/) && ($1 in size) && !src($5) { done += size[$1]; moved[$1] = 1 }
        END { for (r in part) if (!(r in moved)) done += part[r]; if (total > 0) printf "%d %d", done, total }' \
        <(cat "$KEEP/before/files/mediacache_exclude.txt" "$D/mediacache/mediacache_exclude.txt" 2>/dev/null; echo) \
        "$KEEP/before/inventory/$1.tsv" \
        <(for b in $(bases); do
              base_asleep "$b" && continue
              [[ -d /mnt/$b/$1 ]] && find "/mnt/$b/$1" \( "${_INV_PRUNE[@]}" \) -prune -o -type f -name '*.partial' \
                  -printf "%P\t%b\t$b\n" 2>/dev/null | sed 's/\.partial\t/\t/'
          done; echo) \
        "$2"
}

# the last look after the flow — once per check run (INV-PAGE and INV-BUBBLE share it)
_ck_final_look() {
    [[ -f $KEEP/.final-look && ( ! -f $KEEP/.ask-at || $KEEP/.final-look -nt $KEEP/.ask-at ) ]] && return 0
    bubble_look final >/dev/null 2>&1
    touch "$KEEP/.final-look"
}
_ck_mac_n() { grep -c "^$1	" "${REPORT%.md}.pending" 2>/dev/null || echo 0; }

# INV-TICK — lib.sh's check, its end measured anew (scenarios-helpers, 2026-10-19). lib.sh took the gap from the last
# pulse its sampler saw to «now»; the sampler stops at snap_after and the checks before INV-TICK take seconds (INV-REPLAN
# a replan), so a pulse 20 s before snap_after and 6–8 s of checks read as a 26–28 s gap (batch A, B5 and M1-stop at
# 22:43:01 / 22:44:23, 6 and 8 s after snap_after) while the agent beat every 20 s. Now: the gaps between the pulses the
# sampler saw, and at the end the heartbeat's age right now (its own mtime) — a stuck agent still shows, a stopped
# sampler doesn't
check_inv_tick() {
    local gap ms t0 age
    [[ -s $KEEP/.pulse ]] || { echo "no heartbeat samples (snap_before starts them)"; return 3; }
    # mtimes from before the scenario began are a clock step's leftovers, not a pulse: put_files --age writes with the
    # clock set back 40 days, and a heartbeat written meanwhile carries that time until the agent's next beat (M3,
    # 2026-10-22: «gap 3456020 s» = 40 days) — a stalled agent still shows, its mtimes stay recent
    gap=$(awk -v lo="$(( ${SC_START:-0} - 120 ))" '$1 < lo {next} !n++{p=$1} $1!=p{if ($1-p>g) g=$1-p; p=$1} END{print g+0}' "$KEEP/.pulse")
    age=$(_agent_age)
    t0=$(date +%s%N)
    php "$SC_DIR/ask.php" --wait 5 office.ping '{}' >/dev/null 2>&1
    ms=$((($(date +%s%N) - t0) / 1000000))
    if ((gap > 25)); then
        echo "heartbeat gap ${gap} s"
        return 1
    fi
    if ((age > 25)); then
        echo "heartbeat ${age} s old now"
        return 1
    fi
    if ((ms > 1000)); then
        echo "office.ping ${ms} ms"
        return 1
    fi
    echo "heartbeat gap ≤ ${gap} s, now ${age} s old, ping ${ms} ms"
}

# INV-PAGE — the page says no «?», no raw key, no contradiction: built on the Mac from each look's state files
check_inv_page() {
    _ck_final_look
    if [[ -s $KEEP/.page-red ]]; then
        awk -F'\t' '{printf "%s%s (%s): %s", (NR>1?"; ":""), $2, $1, $3}' "$KEEP/.page-red" | head -c 500
        echo "; pending (mac): $(_ck_mac_n INV-PAGE) page looks"
        return 1
    fi
    echo "pending (mac): $(_ck_mac_n INV-PAGE) page looks queued ($(cat "$KEEP/.looks" 2>/dev/null || echo 0) looks)"
    return 2
}

# INV-BUBBLE — bubbles, greetings and tiles say what is true now: the greetings judged here, the rest on the Mac
check_inv_bubble() {
    _ck_final_look
    if [[ -s $KEEP/.bubble-red ]]; then         # a rule that doesn't evaluate
        awk -F'\t' '{printf "%s%s (%s): %s", (NR>1?"; ":""), $2, $1, $3}' "$KEEP/.bubble-red" | head -c 500
        echo
        return 1
    fi
    echo "pending (mac): $(_ck_mac_n INV-BUBBLE) page checks (greetings drawn once each)"
    return 2
}

# ------------------------------------------------------------------------------------------------------------- replan
# INV-REPLAN — a plan made anew without a change lists no change: Mr. Backupsy's Apply dialog list (plan-changes.mjs,
# desk.js's own code) = the base's known list (base/<host>/plan-changes.known) + expect_changes, nothing else; the
# plan's messages carry no «changes something» code unless announced. Ms. Moverelli's part (after one of her flows):
# her settings saved again without a change leave smart_mover.ini as it was.
_ck_known_changes() {
    local role=other f
    host_is tower && role=tower
    host_is test3 && role=test3
    f=$SC_DIR/base/$role/plan-changes.known
    # the base profile the server is on (base.sh --profile <name> notes it on the flash): its own list when it has one
    local pr; pr=$(cat "$OFFICE_FLASH/scenarios-profile" 2>/dev/null)
    [[ -n $pr && -f $SC_DIR/base/$role/plan-changes.$pr.known ]] && f=$SC_DIR/base/$role/plan-changes.$pr.known
    [[ -f $f ]] && grep -v '^[[:space:]]*#' "$f" | sed '/^[[:space:]]*$/d'
}
# values_unknown: diff lines of flat ini values («< key=value» / «> key=value», stdin) without what any Apply writes on this
# base: a share's identity keys (id, locations — setup.sh spots renames and moves by them; Tower's uso-yes is a folder
# while the base's settings.ini names a dataset) and the base's known changes (plan-changes.known: Tower's [partner])
values_unknown() {
    local known; known=$(_ck_known_changes | sed 's/[][\.*^$|+?(){}]/\\&/g' | paste -sd'|' -)
    grep -vE '^[<>] share\|[^|]*\|(id|locations)=' | if [[ -n $known ]]; then grep -vE "^[<>] ($known)="; else cat; fi
}
_ck_engine_free() { ! lock_held "$UB/state/lock"; }
_ck_change_ok() {   # <key>: in the known list or an expect_changes line (a trailing * matches the rest)
    local k=$1 p
    while IFS= read -r p; do
        [[ -z $p ]] && continue
        if [[ $p == *'*' ]]; then [[ $k == "${p%\*}"* ]] && return 0; else [[ $k == "$p" ]] && return 0; fi
    done < <(_ck_known_changes; cat "$KEEP/.expect-changes" 2>/dev/null)
    return 1
}
check_inv_replan() {
    local bad=() plan=$KEEP/after/replan.json keys k codes
    if _ck_is_hired moverelli && [[ -f $KEEP/.mv-touched && -f $D/moverelli/smart_mover.ini ]]; then
        local before s
        before=$(md5sum <"$D/moverelli/smart_mover.ini")
        s=$(php "$SC_DIR/ask.php" --wait 120 moverelli.refresh '{}' >/dev/null 2>&1; jq -c '.settings' "$D/moverelli.json")
        if php "$SC_DIR/ask.php" --wait 120 moverelli.save "$(jq -cn --argjson s "$s" '{settings: $s}')" 2>/dev/null | jq -e .ok >/dev/null; then
            [[ $(md5sum <"$D/moverelli/smart_mover.ini") == "$before" ]] || bad+=("Ms. Moverelli: saving her settings unchanged changed smart_mover.ini")
        else
            bad+=("Ms. Moverelli: saving her settings unchanged was refused")
        fi
    fi
    if ! _ck_is_hired backup || [[ ! -f $UB/settings.ini ]]; then
        ((${#bad[@]})) && { echo "${bad[*]}"; return 1; }
        echo "Mr. Backupsy not set up here"
        return 3
    fi
    # the engine's lock a moment after an update or an agent start (its first look, the --recover): waited for, 5 min
    # at most — M22 found it held 1 s after OF-UPDATE (2026-10-22) and gave up at once
    lock_held "$UB/state/lock" && WAIT_SOFT=1 wait_for 300 "the engine's lock free" _ck_engine_free >/dev/null 2>&1
    lock_held "$UB/state/lock" && { echo "a backup run holds the engine — no plan now${bad:+; ${bad[*]}}"; ((${#bad[@]})) && return 1; return 2; }
    # «Look at the server again» — straight through ask.php (the check's own look, not one of the scenario's requests)
    _setup_done || WAIT_SOFT=1 wait_for 900 "a setup look to end" _setup_done >/dev/null 2>&1
    local t0 out
    t0=$(_sc_now)
    out=$(php "$SC_DIR/ask.php" --wait 120 backup.setup_plan '{"measure":false}' 2>/dev/null)
    if ! jq -e .ok <<<"$out" >/dev/null 2>&1; then
        local key; key=$(jq -r '.error.key // "?"' <<<"$out")
        # refused with the very key the scenario's state makes every look end in (expect_err <key> green: B14 perms —
        # the engine refuses settings.ini 666 by design): no plan can be made here, n/a — not «pending» for ever
        if ((${#bad[@]} == 0)) && grep -qP "^expect_err\t\Q$key\E\tgreen\t" "$KEEP/.rows" 2>/dev/null; then
            echo "no plan here: setup_plan refused with $key, as the scenario's state makes it (expect_err)"; return 3
        fi
        echo "no plan now: setup_plan refused ($key)${bad:+; ${bad[*]}}"; ((${#bad[@]})) && return 1; return 2
    fi
    sleep 2
    WAIT_SOFT=1 wait_for 900 "the replan to end" _setup_done >/dev/null 2>&1
    local i
    for ((i = 0; i < 5; i++)); do
        php "$SC_DIR/ask.php" --wait 120 backup.setup_get '{}' 2>/dev/null | jq '.plan // empty' >"$plan"
        jq -e '(.P | type) == "object"' "$plan" >/dev/null 2>&1 && break
        sleep 3
        WAIT_SOFT=1 wait_for 600 "the replan to end" _setup_done >/dev/null 2>&1
    done
    jq -e '(.P | type) == "object"' "$plan" >/dev/null 2>&1 || { echo "no plan from setup_get${bad:+; ${bad[*]}}"; return 1; }
    # the plan made for this check, not an older one (a refused or slow tour leaves the last plan in place)
    jq -e --argjson t "$t0" '(.time // 0) >= $t - 5' "$plan" >/dev/null 2>&1 ||
        { echo "no fresh plan (the newest is from $(jq -r '.time // 0' "$plan" | xargs -I{} date -d @{} +%T 2>/dev/null))${bad:+; ${bad[*]}}"; ((${#bad[@]})) && return 1; return 2; }
    cp "$UB/settings.ini" "$KEEP/after/replan-settings.ini"
    # the plan's messages: no code that says «something changed» unless the scenario announced a change
    codes=$(jq -r '[.messages[]?.code] | map(select(IN("app_gone","source_gone","dump_gone","partner_gone","settings_error","decision_invalid"))) | unique | join(",")' "$plan")
    [[ -n $codes && ! -s $KEEP/.expect-changes ]] && bad+=("plan messages: $codes")
    if command -v node >/dev/null 2>&1; then
        keys=$(node "$SC_DIR/plan-changes.mjs" "$plan" "$UB/settings.ini" 2>"$KEEP/after/plan-changes.err" | jq -r '.[].key' 2>/dev/null)
        printf '%s\n' "$keys" >"$KEEP/after/plan-changes.txt"
        [[ -s $KEEP/after/plan-changes.err ]] && bad+=("plan-changes.mjs: $(head -c 160 "$KEEP/after/plan-changes.err")")
        local extra=() missing=()
        while IFS= read -r k; do [[ -n $k ]] && ! _ck_change_ok "$k" && extra+=("$k"); done <<<"$keys"
        while IFS= read -r k; do [[ -n $k ]] && ! grep -qxF -- "$k" <<<"$keys" && missing+=("$k"); done < <(cat "$KEEP/.expect-changes" 2>/dev/null | grep -v '\*$')
        ((${#extra[@]})) && bad+=("the Apply list names ${#extra[@]} change(s) nothing made: ${extra[*]:0:6}")
        ((${#missing[@]})) && bad+=("announced but not listed: ${missing[*]}")
        if ((${#bad[@]})); then echo "${bad[*]}"; return 1; fi
        echo "the Apply list: $(grep -c . <<<"$keys") change(s), all known ($(_ck_known_changes | grep -c .) base, $(grep -c . "$KEEP/.expect-changes" 2>/dev/null || echo 0) announced)"
        return 0
    fi
    # no node here: the Mac makes the list (want = base known + announced; a * line can't be checked there)
    local want
    want=$( (_ck_known_changes; grep -v '\*$' "$KEEP/.expect-changes" 2>/dev/null) | sed '/^$/d' | jq -R . | jq -sc 'unique')
    ((${#bad[@]})) && { echo "${bad[*]}"; return 1; }
    queue_mac INV-REPLAN plan_changes "$plan" "$KEEP/after/replan-settings.ini" "$want"
    echo "pending (mac): no node on this server"
    return 2
}

# INV-STOPPED-KEEPS — whether something runs never changes what is saved: for every container stopped now, its saved
# keys stay in the plan as they are, a stopped Nextcloud is listed with running:false, its maintenance key kept
check_inv_stopped_keeps() {
    local plan=$KEEP/after/replan.json stopped bad=() n k
    has docker || { echo "Docker isn't running"; return 3; }
    stopped=$(docker ps -a --filter status=exited --filter status=created --format '{{.Names}}' 2>/dev/null)
    [[ -n $stopped ]] || { echo "nothing stopped"; return 3; }
    [[ -f $plan ]] || { echo "no replan to compare (INV-REPLAN made none)"; return 3; }
    local ini=$UB/settings.ini
    for n in $stopped; do
        # its [app "<name>"] keys in settings.ini: the plan proposes them unchanged
        while IFS='=' read -r k _; do
            [[ -n $k ]] || continue
            local saved prop
            saved=$(_ini_flat "$ini" | sed -n "s/^app|$n|$k=//p" | head -1)
            prop=$(jq -r --arg k "app|$n|$k" '.P[$k] // empty | if type == "array" then join(",") else tostring end' "$plan")
            [[ -z $prop || $prop == "$saved" ]] || bad+=("app|$n|$k: saved $saved, plan $prop")
        done < <(_ini_flat "$ini" | sed -n "s/^app|$n|\([^=]*\)=.*/\1=/p" | sort -u)
    done
    if grep -qix nextcloud <<<"$stopped"; then
        jq -e '[.nextcloud[]? | select(.running == false)] | length > 0' "$plan" >/dev/null ||
            bad+=("the plan doesn't list the stopped Nextcloud with running:false")
        if _ini_flat "$ini" | grep -q '^nextcloud|.*|preexisting_maintenance='; then
            jq -e '.P | keys | map(select(test("^nextcloud\\|.*\\|preexisting_maintenance$"))) | length > 0' "$plan" >/dev/null ||
                bad+=("preexisting_maintenance dropped from the plan")
        fi
    fi
    if ((${#bad[@]})); then echo "${bad[*]:0:4}"; return 1; fi
    echo "stopped: $(paste -sd' ' <<<"$stopped") — their saved keys kept"
}

# INV-SETUP-MSGS — no setup message whose state isn't there, each with its text
check_inv_setup_msgs() {
    local plan=$KEEP/after/replan.json bad=() code share en=$SC_TREE/public/desks/backup/lang/en.json
    [[ -f $plan ]] || plan=$UB/state/setup-plan.json
    [[ -f $plan ]] || { echo "no setup plan"; return 3; }
    # a plan made before the scenario's state says what was true then (2026-10-22: the base's plan with Docker on, judged
    # with Docker off — «docker_volumes without a volume»): only a plan of this scenario is judged
    jq -e --argjson t "${SC_START:-0}" '(.time // 0) >= $t' "$plan" >/dev/null 2>&1 ||
        { echo "no plan made in this scenario (the newest is from $(jq -r '.time // 0' "$plan" | xargs -I{} date -d @{} +%T 2>/dev/null))"; return 3; }
    while IFS=$'\t' read -r code share; do
        [[ -n $code ]] || continue
        # docker_volumes and more have no setup.msg text of their own: the page draws them through the volume items and
        # as the general tile's second line (public/desks/backup/desk.js setupGeneral; batch E fix round, perms)
        case $code in docker_volumes|more) ;; *)
            jq -e --arg k "setup.msg.$code" 'has($k)' "$en" >/dev/null 2>&1 || bad+=("$code: no text setup.msg.$code") ;;
        esac
        case $code in
            nextcloud_stopped) docker ps -a --filter status=exited --format '{{.Names}}' 2>/dev/null | grep -qix nextcloud || bad+=("nextcloud_stopped while Nextcloud runs") ;;
            docker_volumes) [[ -n $(docker volume ls -q 2>/dev/null) ]] || bad+=("docker_volumes without a volume") ;;
            vm_freeze_no_agent) [[ -n $(virsh list --all --name 2>/dev/null | sed '/^$/d') ]] || bad+=("vm_freeze_no_agent without a VM") ;;
            kopia_not_running) has kopia && bad+=("kopia_not_running while Kopia runs") ;;
            share_no_snapshots)
                if [[ -n $share ]]; then
                    local b fs snapless=0
                    for b in $(bases); do
                        [[ -d /mnt/$b/$share ]] || continue
                        fs=$(stat -f -c %T "/mnt/$b" 2>/dev/null)
                        [[ $fs == zfs || $fs == btrfs ]] || snapless=1
                    done
                    ((snapless)) || bad+=("share_no_snapshots for $share, whose parts all take snapshots")
                fi ;;
        esac
    # params is an object or, for a message without any, an empty list: `.params.share` on a list stops jq at that
    # message — every later code went unchecked (batch E fix round)
    done < <(jq -r '.messages[]? | [.code, ((.params | objects | .share) // "")] | @tsv' "$plan" 2>/dev/null)
    if ((${#bad[@]})); then echo "${bad[*]:0:4}"; return 1; fi
    echo "$(jq '[.messages[]?] | length' "$plan") message(s), each true and with its text"
}

# ------------------------------------------------------------------------------------------------------------ server
# INV-NC-MAINT-OFF — Nextcloud isn't left in maintenance mode (when it runs); no «stuck» notification when it is stopped
check_inv_nc_maint_off() {
    has docker || { echo "Docker isn't running"; return 3; }
    local nc out
    nc=$(docker ps -a --format '{{.Names}} {{.State}} {{.Image}}' 2>/dev/null | awk 'tolower($3) ~ /nextcloud/ && tolower($1) !~ /mariadb|redis|db/ {print $1, $2; exit}')
    [[ -n $nc ]] || { echo "no Nextcloud"; return 3; }
    if [[ ${nc#* } != running ]]; then
        local stuck
        stuck=$(comm -13 <(sort "$KEEP/before/notify.txt") <(sort "$KEEP/after/notify.txt") 2>/dev/null | while read -r f; do
            grep -l 'maintenance' "$NOTIFY_DIR"/{unread,archive}/"$f" 2>/dev/null; done | head -1)
        [[ -n $stuck ]] && { echo "a maintenance notification while ${nc% *} is stopped: $(basename "$stuck")"; return 1; }
        echo "${nc% *} is stopped — not asked"
        return 0
    fi
    # config.php itself (what occ maintenance:mode prints from — but occ needs the database first: with it stopped occ
    # fails and its words read like «enabled», batch B 2026-10-19)
    out=$(timeout 30 docker exec -u www-data "${nc% *}" php -r 'include "/var/www/html/config/config.php"; echo empty($CONFIG["maintenance"]) ? "off" : "on";' 2>/dev/null)
    case $out in
        off) echo "${nc% *}: maintenance mode off (config.php)"; return 0 ;;
        on) echo "${nc% *} is in maintenance mode (config.php)"; return 1 ;;
    esac
    out=$(timeout 60 docker exec -u www-data "${nc% *}" php occ maintenance:mode 2>&1)
    if grep -qi 'disabled' <<<"$out"; then echo "${nc% *}: maintenance mode off"; return 0; fi
    if grep -qi 'enabled' <<<"$out"; then
        # it was on before the scenario? (base: off) — the scenario may announce it with allow
        echo "${nc% *} is in maintenance mode"
        return 1
    fi
    echo "occ didn't answer: ${out:0:120}"
    return 2
}

# INV-MOUNTS-GONE — no snapshot left mounted after a run (unless keep_mounts = yes)
check_inv_mounts_gone() {
    local m
    m=$(grep -c ' /mnt/addons/UnraidSecretaryOffice/\(snapshots\|btrfs-snap\)/' /proc/mounts)
    if ((m > 0)); then
        grep -qs '^keep_mounts *= *yes' "$UB/settings.ini" && { echo "$m mounted — keep_mounts = yes"; return 0; }
        echo "$m snapshot mount(s) left: $(grep ' /mnt/addons/UnraidSecretaryOffice/' /proc/mounts | awk '{print $2}' | head -2 | paste -sd' ' -)"
        return 1
    fi
    echo "none mounted"
}

# INV-NO-MNT-OPEN — nothing of the office's holds a file or folder under /mnt open (the array could not stop):
# the agent, its children and php-fpm — cwd and open descriptors. Three looks 1 s apart, a hold counts when every look
# sees it: the agent's loop opens its mailbox folder for a moment many times a second (scandir) - one look caught that
# on test3 (2026-12-05, «pid … (php) holds …/data/mailbox»), a hold that keeps the array from stopping stays
_ck_mnt_holds() {
    local pids=() p x
    p=$(jq -r '.pid // empty' "$RUN/agent.json" 2>/dev/null)
    [[ -n $p ]] && pids+=("$p" $(pgrep -P "$p" 2>/dev/null))
    pids+=($(pgrep -f '[n]ightshift|agent\.php night' 2>/dev/null))
    for p in "${pids[@]}"; do
        [[ -d /proc/$p ]] || continue
        x=$(readlink "/proc/$p/cwd" 2>/dev/null)
        [[ $x == /mnt/* ]] && echo "pid $p ($(cat /proc/$p/comm)) cwd $x"
        ls -l "/proc/$p/fd" 2>/dev/null | awk '{print $NF}' | grep '^/mnt/' | grep -v '/mnt/addons/' | sort -u \
            | sed "s|^|pid $p ($(cat /proc/$p/comm 2>/dev/null)) holds |"
    done
    echo "#looked ${#pids[@]}"
}
check_inv_no_mnt_open() {
    local bad=() x l1 l2 l3 n
    l1=$(_ck_mnt_holds); sleep 1; l2=$(_ck_mnt_holds); sleep 1; l3=$(_ck_mnt_holds)
    n=$(sed -n 's/^#looked //p' <<<"$l3")
    while IFS= read -r x; do
        [[ -n $x && $x != '#'* ]] && grep -qxF -- "$x" <<<"$l2" && grep -qxF -- "$x" <<<"$l3" && bad+=("$x")
    done <<<"$l1"
    if [[ -f $KEEP/.of-array ]]; then
        grep -q '^rc=1' "$KEEP/.of-array" && bad+=("before the array stop: $(head -1 "$KEEP/.of-array")")
        x=$(sed -n 's/^stop_seconds=//p' "$KEEP/.of-array")
        [[ -n $x ]] && ((x > 120)) && bad+=("the array stop took $x s")
    fi
    if ((${#bad[@]})); then echo "${bad[*]:0:3}"; return 1; fi
    echo "nothing open under /mnt (${n:-0} processes looked at, three looks)"
}

# INV-COMPARE — what came back is what lay in the moment (diff -r, owner and mode the same) — compared by the restore
# flow the moment its job ended (flows.sh _rs_compare: an app started again changes its files afterwards)
check_inv_compare() {
    [[ -s $KEEP/compare.tsv ]] || { echo "nothing restored"; return 3; }
    local bad n
    n=$(grep -c . "$KEEP/compare.tsv")
    bad=$(awk -F'\t' '$4 != "ok" {printf "%s%s: %s", (c++ ? "; " : ""), $3, $4}' "$KEEP/compare.tsv")
    [[ -z $bad ]] || { echo "${bad:0:400}"; return 1; }
    echo "$n restored = the moment's content"
}

# INV-MIGRATE-IDEMPOTENT — a second update changes nothing: OF-UPDATE's command again, then no new migration line, no
# new *.before-* file, the same version
check_inv_migrate_idempotent() {
    [[ -f $KEEP/.of-update ]] || { echo "no update in this scenario"; return 3; }
    local cmd v1 v2 mig before
    cmd=$(cat "$KEEP/.of-update")
    v1=$(_of_versions)
    agent_log_mark second-update
    touch "$KEEP/.second-update"
    agent_mark_restart >/dev/null
    _st_clean bash -c "$cmd" >"$KEEP/of-second-update.log" 2>&1
    # nothing newer: the plugin manager installs nothing and the agent goes on (no restart awaited — softly)
    WAIT_SOFT=1 wait_for 60 "a new agent after the second update" _agent_ready "$(cat "$KEEP/.restart-from" 2>/dev/null)" >/dev/null 2>&1
    sleep 5
    v2=$(_of_versions)
    mig=$(agent_log_since second-update | grep -E '→|Migrat' | head -2)
    before=$(find "$D" -name '*.before-*' -newer "$KEEP/.second-update" 2>/dev/null | head -2)
    local bad=()
    [[ $v1 == "$v2" ]] || bad+=("version $v1 → $v2")
    [[ -n $mig ]] && bad+=("migration again: ${mig//$'\n'/ | }")
    [[ -n $before ]] && bad+=("new ${before//$'\n'/ }")
    if ((${#bad[@]})); then echo "${bad[*]}"; return 1; fi
    echo "the second update changed nothing ($v2)"
}

# ------------------------------------------------------------------------------------------------------------ counts
# INV-COUNTS, Mr. Restori's part — his packages = the place's folders with a manifest
check_inv_counts_restore() {
    local rj=$D/restore.json share on_disk in_state
    _ck_is_hired restore || { echo "not hired"; return 3; }
    [[ ${COUNTS_NO_LOOK:-} ]] || php "$SC_DIR/ask.php" --wait 300 restore.refresh '{}' >/dev/null 2>&1
    [[ -f $rj ]] || { echo "no restore.json"; return 3; }
    [[ -n $PLACE ]] || { echo "no backup place"; return 3; }
    share=${PLACE#/mnt/user/}; share=${share%%/*}
    share_asleep "$share" && { echo "the place's share sleeps"; return 3; }
    local kind bad=()
    for kind in apps vms; do
        on_disk=$(find "$PLACE/$kind" -mindepth 2 -maxdepth 2 -name manifest.json 2>/dev/null | wc -l)
        in_state=$(jq "(.$kind // []) | length" "$rj")
        [[ $on_disk == "$in_state" ]] || bad+=("$kind: place $on_disk ≠ page $in_state")
    done
    if ((${#bad[@]})); then echo "${bad[*]}"; return 1; fi
    echo "apps $(jq '(.apps // []) | length' "$rj"), vms $(jq '(.vms // []) | length' "$rj") as on the place"
}

# INV-COUNTS, Ms. Moverelli's part — after a real run in this scenario: what her last run says it moved per share =
# the tracked shares' files whose disk changed (the inventories before/after)
check_inv_counts_moverelli() {
    local mj=$D/moverelli.json s moved_fs moved_her bad=() n=0
    _ck_is_hired moverelli || { echo "not hired"; return 3; }
    [[ -f $KEEP/.mv-touched && -s $KEEP/.shares ]] || { echo "no run of hers with a tracked share"; return 3; }
    local started
    started=$(jq -r '.last.started // 0' "$mj" 2>/dev/null)
    [[ $started =~ ^[0-9]+$ ]] && ((started >= SC_START)) && [[ $(jq -r '.last.mode // ""' "$mj") == run ]] ||
        { echo "no real run of hers in this scenario"; return 3; }
    while IFS= read -r s; do
        # the files of the share whose disk or pool changed between before and after
        moved_fs=$(awk -F'\t' 'NR == FNR { if ($0 !~ /^#/) at[$1] = $5; next } ($0 !~ /^#/) && ($1 in at) && at[$1] != $5 { n++ } END { print n + 0 }' \
            "$KEEP/before/inventory/$s.tsv" "$KEEP/after/inventory/$s.tsv")
        moved_her=$(jq -r --arg s "$s" '[.last.shares[]? | select(.share == $s) | (.moved // 0)] | add // empty' "$mj")
        [[ -n $moved_her ]] || continue
        n=$((n + 1))
        [[ $moved_fs == "$moved_her" ]] || bad+=("$s: she says $moved_her moved, the disks show $moved_fs")
    done <"$KEEP/.shares"
    ((n)) || { echo "her last run names no tracked share"; return 3; }
    if ((${#bad[@]})); then echo "${bad[*]}"; return 1; fi
    echo "$n share(s): her counts = the disks"
}

# ------------------------------------------------------------------------------------------------------------- final
# INV-BACKUP-AFTER — a backup now, with the state as the user lives with it: ok, or only the warnings announced
check_inv_backup_after() {
    _ck_is_hired backup && [[ -f $UB/settings.ini ]] || { echo "Mr. Backupsy not set up"; return 3; }
    minute_wait >/dev/null 2>&1
    local out st=$UB/state/status.json r w e codes unexpected=()
    out=$(php "$SC_DIR/ask.php" --wait 120 backup.start '{"mode":"backup"}' 2>/dev/null)
    jq -e '.ok' <<<"$out" >/dev/null 2>&1 || { echo "the start was refused: $(jq -r '.error.key // "?"' <<<"$out")"; return 1; }
    printf '%s 0\n' "$(_sc_now)" >"$KEEP/.ask-at"
    wait_backup 7200 >/dev/null 2>&1 || { echo "the run did not end"; return 1; }
    r=$(jq -r '.result // ""' "$st"); w=$(jq -r '.warnings // 0' "$st"); e=$(jq -r '.errors // 0' "$st")
    evidence "$UB/logs/run-$(jq -r '.run // ""' "$st").log" backup-after.log >/dev/null 2>&1
    [[ $r == ok ]] && { echo "ok"; return 0; }
    if [[ $r == warnings && $e == 0 ]]; then
        codes=$(_ck_warning_codes)
        local c
        for c in $codes; do grep -qxF -- "$c" "$KEEP/.expect-warnings" 2>/dev/null || unexpected+=("$c"); done
        ((${#unexpected[@]})) || { echo "warnings as announced: $(paste -sd' ' <<<"$codes")"; return 0; }
        echo "$w warning(s), not announced: ${unexpected[*]:0:5}"
        return 1
    fi
    echo "result $r, errors $e, warnings $w: $(jq -r '.message // ""' "$st")"
    return 1
}
# the codes of the last run's warnings: the engine's drift codes, its coded warnings (warning_items, engine 2.42) and its
# WARNING lines' first words (a check may read the log — the office itself never does). Not the base's own: Tower's stack
# immich-new is made without compose files (apps.sh) - said since ever, with a code since engine 2.99.12
_ck_warning_codes() {
    local st=$UB/state/status.json log
    {
        jq -r '[.drift[]?, .differences[]?, .warning_items[]?] | .[] | objects
            | select((.code == "package_no_compose" and (.params.name // "") == "immich-new") | not) | (.code // empty)' "$st" 2>/dev/null   # (.drift is counts)
        log=$UB/logs/run-$(jq -r '.run // ""' "$st").log
        grep -oE 'WARNING[: ]+\[?[a-z_]+' "$log" 2>/dev/null | sed -E 's/WARNING[: ]+\[?//'
    } | sort -u
}

# INV-DRILL-GREEN — Mr. Restori's drill passes (steps ok or not checked, each with its reason, never failed); no drill
# leftovers after it
check_inv_drill_green() {
    _ck_is_hired restore || { echo "Mr. Restori not hired"; return 3; }
    local out stamp token r
    out=$(php "$SC_DIR/ask.php" --wait 300 restore.drill_plan '{}' 2>/dev/null)
    jq -e '.ok' <<<"$out" >/dev/null 2>&1 || { echo "drill_plan refused: $(jq -r '.error.key // "?"' <<<"$out")"; return 1; }
    if [[ $(jq '(.preview.blockers // []) | length' <<<"$out") != 0 ]]; then
        # nothing to practise on (no package, no Kopia snapshot yet): not applicable, not a failed drill
        [[ $(jq -r '.preview.blockers[0].key' <<<"$out") == drill_nothing ]] && { echo "nothing to practise on yet (drill_nothing)"; return 3; }
        # the base's scheduled backup within the next 45 min: his refusal is right (15 min before it), not a failed
        # drill (Tower's 04:30 met this check at 04:09 — release 1.81.0's fourth try, 2026-10-31)
        if [[ $(jq -r '.preview.blockers[0].key' <<<"$out") == drill_deadline ]]; then
            local nb; nb=$(jq -r '.preview.blockers[0].params.time // 0' <<<"$out")
            [[ $nb =~ ^[0-9]+$ ]] && ((nb - $(_sc_now) <= 2700)) \
                && { echo "the scheduled backup ($(date -d "@$nb" +%H:%M)) comes too soon for a drill (drill_deadline): not a failed drill"; return 3; }
        fi
        echo "the drill is blocked: $(jq -c '[.preview.blockers[].key]' <<<"$out")"
        return 1
    fi
    stamp=$(jq -r .preview.stamp <<<"$out"); token=$(jq -r .preview.token <<<"$out")
    local t0
    t0=$(_sc_now)
    out=$(php "$SC_DIR/ask.php" --wait 300 restore.drill_start "$(jq -cn --arg s "$stamp" --arg t "$token" '{stamp: $s, token: $t}')" 2>/dev/null)
    jq -e '.ok' <<<"$out" >/dev/null 2>&1 || { echo "drill_start refused: $(jq -r '.error.key // "?"' <<<"$out")"; return 1; }
    local id
    id=$(jq -r '.id // empty' <<<"$out")
    WAIT_SOFT=1 wait_for 120 "the drill to begin" _drill_begun "$t0" >/dev/null 2>&1
    wait_for 7200 "the drill" _drill_done >/dev/null 2>&1 || { echo "the drill did not end"; return 1; }
    evidence "$D/restore-drill/$id/log.txt" drill-log.txt >/dev/null 2>&1
    r=$(_drill_result "$id")
    [[ $r == passed* ]] || { echo "drill $id: $r"; return 1; }
    local left
    left=$(check_inv_leftover)
    (($? == 0)) || { echo "drill $r, but leftovers: $left"; return 1; }
    echo "drill $r"
}

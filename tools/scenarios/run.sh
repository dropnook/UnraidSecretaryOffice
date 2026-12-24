#!/bin/bash
# The scenarios from this Mac (playbook §5): this clone's tree to the test VM, the VM reset to its base, the scenarios
# one by one there (tools/scenarios/run-local.sh), the Mac-side checks completed, the reports collected.
#
#   bash tools/scenarios/run.sh <tower|test3|test4> [--all | --desk backup,… | --only name[:arg],…] [--no-sync] [--no-reset]
#                               [--keep] [--no-nightly] [--powercut] [--dev-sync] [--timeout s] [--profile <p>] [--wait s]
#   (one run per server at a time, from before the code goes there to the last report: the Mac's lock and no other run there -
#   tower-lock.sh -, and dev-sync under the server's scenario lock too. Held by someone: waited for, at most --wait s, 1800;
#   then nothing is touched, exit 5)
#   (--powercut: the `# needs-powercut:` scenarios too — sysrq b; only on a VM booting from a vdisk, or the owner nearby)
#   (--profile <p>: every scenario on that base profile — base.sh --profile, Tower's «mixed»: base/tower/profile-mixed.env;
#   without it a scenario's `# base-profile: <p>` line picks it, else the default: the base is reset whenever the next
#   scenario's profile is not the one the server is on)
#
#   1. rsync -a --delete --exclude .git ./ → <vm>:/tmp/uso-scenarios/tree[-<worktree>]/ (unless --no-sync), its git describe beside it;
#      --dev-sync: then plugin/dev-sync.sh there - the code under test into the plugin (off by default: wave 1 tests the
#      released plugin; never on USOPartner).
#   2. base.sh (unless --no-reset).
#   3. Each scenario (--all: every one, --desk: a desk's — the `# run-late: <n>` ones last, by n, each after a base
#      reset; --only: these, in this order; `name:arg` hands arg to it as $1):
#      run-local.sh --one there. Exit 3 (dirty), a timeout or an error → base.sh before the next (not with --keep).
#      Reboot halves (<name>-pre.sh, <name>-post.sh): pre, the reports copied here, the reboot (the runner's when pre left
#      the VM up), then wait for ssh, the array Started and a fresh heartbeat; the tree and the reports back; post.
#   4. The reports to ~/Claude_USO/UnraidSecretaryOffice-briefs/scenarios/<date>/<host>[-<worktree>]/ (<name>.md, .result, .pending, .out,
#      run.info, base-*.log); Mac-side checks of <name>.pending (plan_changes: tools/scenarios/plan-changes.mjs on the
#      copied plan, page_text / page_clean / page_value: page.mjs on the copied state files, page_truth (INV-TRUTH):
#      truth.mjs on the copied look and its truth.json — with the page of the release
#      the scenario installed (IN-DOWNGRADE <tag>; USO_PAGE_TREE=<tag> for all) — done here right after each scenario
#      (its state files are on the VM then: a later reboot cell empties /tmp/uso-keep) - a failing one turns the
#      scenario red, and with all of them done a scenario whose other checks were green is green;
#      summary.md (red first) written and printed.
# Hosts: tower (ssh uso-test, 192.168.7.111), test3 (ssh uso-test3, 192.168.7.197) and test4 (ssh uso-test4,
# 192.168.7.193: a second apps server on Unraid 7.3.3) only; USOPartner and nostromo are
# refused by the addresses the VM really has, and a VM with a pool above 70 % full isn't started on (pool-full.sh).
# Exit 0 nothing red, 1 something red/dirty, 2 wrong call or refused, 4 VM unreachable, 5 the server is someone else's now.
set -u
here=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
repo=$(cd "$here/../.." && pwd)
VMDIR=/tmp/uso-scenarios
# a worktree (or USO_RUN_TAG) gets its own tree on the VM and its own report folder: two workers at once don't rsync
# --delete under each other's running scenario or move each other's reports aside (the Tower lock still orders them)
tag=${USO_RUN_TAG-}
[[ -z $tag && $(basename "$repo") != UnraidSecretaryOffice-local ]] && tag=$(basename "$repo")
tag=${tag//[^A-Za-z0-9_.-]/-}
TREE=$VMDIR/tree${tag:+-$tag}

host=${1:-}
shift || true
sel='--all' sync=1 reset=1 keep=0 nightly=1 devsync=0 tmo=3600 powercut=0 profile='' wait=1800
while (($#)); do
    case $1 in
        --all) sel='--all'; shift ;;
        --desk|--only) sel="$1 ${2:-}"; shift 2 ;;
        --no-sync) sync=0; shift ;;
        --no-reset) reset=0; shift ;;
        --keep) keep=1; shift ;;
        --no-nightly) nightly=0; shift ;;
        --powercut) powercut=1; shift ;;
        --dev-sync) devsync=1; shift ;;
        --timeout) tmo=${2:-3600}; shift 2 ;;
        --profile) profile=${2:-}; shift 2 ;;
        --wait) wait=${2:-0}; shift 2 ;;
        -h|--help) sed -n '2,30p' "$0"; exit 0 ;;
        *) echo "run: unknown argument $1" >&2; exit 2 ;;
    esac
done
case $host in
    tower) alias=uso-test ip=192.168.7.111 ;;
    test3) alias=uso-test3 ip=192.168.7.197 ;;
    test4) alias=uso-test4 ip=192.168.7.193 ;;
    -h|--help) sed -n '2,30p' "$0"; exit 0 ;;
    *) echo "usage: run.sh <tower|test3|test4> [--all | --desk … | --only …] [--no-sync] [--no-reset] [--keep] [--no-nightly] [--powercut] [--dev-sync]" >&2; exit 2 ;;
esac

SSH="ssh -o BatchMode=yes -o ConnectTimeout=10 -o ServerAliveInterval=15 -o ServerAliveCountMax=4"
vm() { $SSH "$alias" "$@"; }
say() { echo "run: $*"; }

# never USOPartner (the release canary) or nostromo (real): by the addresses the VM really has
guard() {
    local addrs
    addrs=$(vm "ip -4 -o addr show | awk '{print \$4}' | cut -d/ -f1") || { say "$host ($alias) not reachable"; exit 4; }
    if grep -qxE '192\.168\.7\.(20|190)' <<<"$addrs" || ! grep -qxF "$ip" <<<"$addrs"; then
        say "$alias is not the test VM $host ($ip) - refused"
        exit 2
    fi
}
guard
# a pool above 70 % full: not started (from 80 % Ms. Moverelli's fill rule moves the base's young files too - four scenarios
# red for the wrong reason, 2026-12-08; pool-full.sh)
full=$(vm "bash -s 70" < "$here/pool-full.sh") || { say "$host: could not ask how full its pools are"; exit 4; }
if [[ -n $full ]]; then
    say "not started: on $host more than 70 % of a pool is used (${full//$'\n'/ %, } %) - make room first (what base.sh set aside: base.sh --prune --dry)"
    exit 2
fi

# the server is this run's from here on: before the first file goes there (tower-lock.sh)
[[ $wait =~ ^[0-9]+$ ]] || { echo "run: --wait takes seconds" >&2; exit 2; }
. "$here/tower-lock.sh"
lock=$(host_lock "$alias")
trap 'lock_drop "$lock"' EXIT
lock_take "$lock" "run.sh ${tag:-main}" "$alias" "$wait"
case $? in
    0) ;;
    4) say "$host ($alias) not reachable"; exit 4 ;;
    *) say "$host is not free - nothing done there: $TOWER_WHY"; exit 5 ;;
esac
stamp=$(date +%Y%m%d-%H%M)
OUT=$VMDIR/$stamp-$host${tag:+-$tag}
local_dir=$HOME/Claude_USO/UnraidSecretaryOffice-briefs/scenarios/$(date +%Y-%m-%d)/$host${tag:+-$tag}
# an earlier run of the day: its reports beside, as <host>-<HHMM> (the summary is this run's alone)
if [[ -n $(ls -A "$local_dir" 2>/dev/null) ]]; then
    was=$(sed -n 's/^stamp=.* \([0-9][0-9]\):\([0-9][0-9]\)$/\1\2/p' "$local_dir/run.info" 2>/dev/null | head -1)
    aside=$local_dir-${was:-earlier}
    [[ -e $aside ]] && aside=$aside-$$
    mv "$local_dir" "$aside" && echo "run: the day's earlier reports moved to $aside"
fi
mkdir -p "$local_dir" || exit 2
opts="--out $OUT --timeout $tmo"
((keep)) && opts="$opts --keep"
((nightly)) || opts="$opts --no-nightly"
((powercut)) && opts="$opts --powercut"
t_start=$SECONDS

sync_tree() {
    vm "mkdir -p $TREE" || return 1
    rsync -a --delete --exclude .git -e "$SSH" "$repo/" "$alias:$TREE/" || return 1
    # the branch and the version as tools/release.sh names it (the last v1.* tag, commits since, the commit)
    printf '%s\n' "$(cd "$repo" && git rev-parse --abbrev-ref HEAD 2>/dev/null) $(cd "$repo" && { git describe --tags --match 'v1.*' --dirty 2>/dev/null || git describe --always --dirty; })" \
        | vm "cat > $TREE/.git-describe"
}
# the code under test into the plugin, never while a scenario or a base reset goes there (75: held longer than --wait)
dev_sync() { vm "flock -o -w $wait -E 75 /tmp/uso-scenarios.lock bash $TREE/plugin/dev-sync.sh"; }
pull() { rsync -a --exclude '*.lock' -e "$SSH" "$alias:$OUT/" "$local_dir/" 2>/dev/null; }

if ((sync)); then
    sync_tree || { say "could not copy the tree to $host"; exit 4; }
    say "tree synced to $host:$TREE ($(vm "cat $TREE/.git-describe"))"
fi
vm "test -f $TREE/tools/scenarios/run-local.sh" || { say "no tree on $host (run without --no-sync once)"; exit 2; }
if ((devsync)); then
    say "dev-sync on $host (the code under test into the plugin)"
    dev_sync
    case $? in
        0) ;;
        75) say "$host is not free - no code installed: its scenario lock is held"; exit 5 ;;
        *) say "dev-sync failed"; exit 1 ;;
    esac
fi
vm "mkdir -p $OUT"

names=$(vm "bash $TREE/tools/scenarios/run-local.sh --list $sel $( ((nightly)) || echo --no-nightly) $( ((powercut)) && echo --powercut)") || exit 2
[[ -n $names ]] || { say "no scenario to run"; exit 2; }
say "$(echo "$names" | wc -l | tr -d ' ') scenario(s): $(echo $names)"

# the base profile a scenario wants (--profile for all, else its `# base-profile:` line, else default) and the server's now
sc_profile() {
    local f=$here/$1.sh p
    [[ -n $profile ]] && { echo "$profile"; return; }
    [[ -f $f ]] || f=$here/$1-pre.sh
    p=$(sed -n '1,30s/^# base-profile: *\([a-z][a-z0-9-]*\).*/\1/p' "$f" 2>/dev/null | head -1)
    echo "${p:-default}"
}
server_profile() { local p; p=$(vm "cat /boot/config/plugins/unraid-secretary-office/scenarios-profile 2>/dev/null"); echo "${p:-default}"; }
base() { vm "bash $TREE/tools/scenarios/run-local.sh --base $opts --profile ${1:-${profile:-default}}"; }
want=$(sc_profile "$(head -1 <<<"$names" | sed 's/:.*//')")
if ((reset)); then
    base "$want" || { say "the base reset failed - no scenario runs on an unknown state"; pull; bash "$here/run-local.sh" --summary "$local_dir"; exit 1; }
fi

# a reboot half: wait for the VM to go away (at most 3 min), come back (15 min), the array Started and a fresh heartbeat
wait_back() {
    local t
    t=$((SECONDS + 180))
    while ((SECONDS < t)) && vm true 2>/dev/null; do sleep 5; done
    t=$((SECONDS + 900))
    until vm true 2>/dev/null; do ((SECONDS < t)) || return 1; sleep 10; done
    t=$((SECONDS + 600))
    until vm 'grep -q "^mdState=\"STARTED\"" /var/local/emhttp/var.ini && f=/var/run/unraid-secretary-office/agent.json && [[ -f $f ]] && (( $(date +%s) - $(stat -c %Y $f) < 60 ))' 2>/dev/null; do
        ((SECONDS < t)) || return 1
        sleep 10
    done
}

# ------------------------------------------------------------------------------------------- the Mac-side checks
rkey() { sed -n "s/^$2=//p" "$1" 2>/dev/null | tail -1; }
setkey() {          # setkey <file> <key> <value>: the key's line replaced (or added)
    local f=$1 tmp
    tmp=$(mktemp)
    grep -v "^$2=" "$f" > "$tmp" 2>/dev/null
    echo "$2=$3" >> "$tmp"
    mv "$tmp" "$f"
}
fetch() {           # fetch <path on VM> <local path>: a file, or a folder's contents
    mkdir -p "$(dirname "$2")"
    if vm "test -d '$1'"; then
        mkdir -p "$2" && vm "tar -C '$1' -cf - ." | tar -C "$2" -xf -
    else
        vm "cat '$1'" > "$2"
    fi
}
# fetch_c <path on VM> <local path>: as fetch, once per mac_check for each path ($work/fc - a scenario's ~17 checks read
# the same states folder, ~4 MB, ~3 s over the VPN each time); a lock folder per path for the checks running at once
fetch_c() {
    local c=$work/fc/$(printf '%s' "$1" | md5 -q 2>/dev/null || printf '%s' "$1" | md5sum | cut -c1-32)
    mkdir -p "$work/fc" "$(dirname "$2")"
    until mkdir "$c.lock" 2>/dev/null; do sleep 0.2; done
    [[ -e $c ]] || fetch "$1" "$c"
    rmdir "$c.lock"
    if [[ -d $c ]]; then mkdir -p "$2" && cp -Rp "$c/." "$2/"; else cp -p "$c" "$2"; fi
}
MAC_JOBS=${USO_MAC_JOBS:-6}   # the Mac-side checks of one scenario at once (node + a headless page each)
# mac_check <name>.pending: its Mac-side checks, done once (mac=done in the result). Run right after each scenario —
# its state files are on the VM then: a reboot cell later in the same call empties /tmp/uso-keep (2026-10-21's full
# run: every scenario before the last reboot «did not draw», 96 red), and a base reset doesn't touch them
mac_check() {
    local pf=$1 n rf work macred i j ptree keep inv kind f popts ltree a b c d e ok detail got code keys want ini args macs pend red
    [[ -s $pf ]] || return 0
    n=$(basename "$pf" .pending)
    rf=$local_dir/$n.result
    [[ $(rkey "$rf" mac) == done ]] && return 0
    work=$(mktemp -d "${TMPDIR:-/tmp}/uso-mac.XXXXXX")
    macred='' i=0
    # the page drawn: the release the scenario installed (state IN-DOWNGRADE <tag>: its page, not this tree's — a page-only
    # fix is red on its older release), USO_PAGE_TREE=<tag> for all, a line's own --tree <tag> for that line
    ptree=${USO_PAGE_TREE-}
    if [[ -z ${USO_PAGE_TREE+x} ]]; then
        keep=$(rkey "$rf" keep)
        [[ $keep == /tmp/uso-keep/* ]] && ptree=$(vm "sed -n 's/^SOURCE=//p' '$keep/state-in-downgrade.env' 2>/dev/null" | tail -1)
        [[ $ptree =~ ^v[0-9]+\.[0-9]+\.[0-9]+[A-Za-z0-9.-]*$ ]] || ptree=''
    fi
    { echo; echo "## Mac-side checks${ptree:+ (the page of $ptree)}"; echo; } >> "$local_dir/$n.md"
    # read from fd 3: ssh in the loop would eat the lines from stdin
    while IFS=$'\t' read -r -u 3 -a f; do
        inv=${f[0]:-} kind=${f[1]:-}
        [[ -n $inv ]] || continue
        # options before the fields (queue_mac <INV> page_text --open …): --open, --tree <tag>, --factor <f>, --slack <s>
        f=("${f[@]:2}") popts=() ltree=$ptree
        while ((${#f[@]})) && [[ ${f[0]} == --* ]]; do
            case ${f[0]} in
                --open) popts+=(--open); f=("${f[@]:1}") ;;
                --tree) ltree=${f[1]:-}; f=("${f[@]:2}") ;;
                --factor|--slack) popts+=("${f[0]}" "${f[1]:-}"); f=("${f[@]:2}") ;;
                *) break ;;
            esac
        done
        [[ -n $ltree ]] && popts+=(--tree "$ltree")
        a=${f[0]:-} b=${f[1]:-} c=${f[2]:-} d=${f[3]:-} e=${f[*]:4}
        i=$((i + 1)) ok=0 detail=''
        # the checks of one scenario side by side (each its own subshell, its line in $work/<i>.res; written in order
        # below): one after another they took ~2 min a scenario, the scenarios' host waiting (release 6b, 2026-12-05)
        while (( $(jobs -rp | wc -l) >= MAC_JOBS )); do sleep 0.2; done
        (
        case $kind in
            plan_changes)
                fetch_c "$a" "$work/$i/plan.json"
                ini=''
                [[ $b != - && -n $b ]] && { fetch_c "$b" "$work/$i/settings.ini"; ini=$work/$i/settings.ini; }
                got=$(node "$here/plan-changes.mjs" "$work/$i/plan.json" $ini 2>&1)
                keys=$(jq -c '[.[].key] | sort' <<<"$got" 2>/dev/null)
                want=$(jq -c 'sort' <<<"${c:-[]}" 2>/dev/null)
                if [[ -n $keys && $keys == "$want" ]]; then ok=1; detail="changes $keys as expected"
                else detail="changes ${keys:-$got}, expected ${want:-$c}"; fi ;;
            page_text)
                fetch_c "$b" "$work/$i/states"
                args=''
                for k in $e; do args="$args --$d $k"; done
                got=$(node "$here/page.mjs" --states "$work/$i/states" "$a" --lang "$c" $args ${popts[@]+"${popts[@]}"} 2>&1 >/dev/null)
                code=$?
                # 2026-12-13: red without a FAIL on a Mac under load (no check of the page's said no): once more, then it counts
                if ((code != 0)) && ! grep -q 'FAIL' <<<"$got"; then
                    got=$(node "$here/page.mjs" --states "$work/$i/states" "$a" --lang "$c" $args ${popts[@]+"${popts[@]}"} 2>&1 >/dev/null)
                    code=$?
                fi
                ((code == 0)) && ok=1
                why=$(grep -E 'FAIL|did not draw|error|no tag' <<<"$got" | head -3 | tr '\n' ';')
                [[ -n $why ]] || why="exit $code: $(tail -3 <<<"$got" | tr '\n' ';' | cut -c1-400)"
                detail="page $a ($c) $d $e: $why"
                ((ok)) && detail="page $a ($c) $d $e: ok" ;;
            page_clean)
                # INV-PAGE: the page from these state files says nothing a page never says (page.mjs --clean)
                fetch_c "$b" "$work/$i/states"
                got=$(node "$here/page.mjs" --states "$work/$i/states" "$a" --lang "$c" --clean ${popts[@]+"${popts[@]}"} 2>&1 >/dev/null)
                code=$?
                again=''
                # 2026-12-24: node itself died on a Mac under load, no word about the page: once more like page_text, the
                # first try's output kept beside the report. A page that says something wrong is red at once, as before
                if ((code != 0)) && ! grep -qE 'FAIL|did not draw|error|no tag' <<<"$got"; then
                    printf '%s\n' "$got" > "$local_dir/$n.page-crash-$i.txt"
                    again=" (the second try: node ended with $code before it said anything, $n.page-crash-$i.txt)"
                    got=$(node "$here/page.mjs" --states "$work/$i/states" "$a" --lang "$c" --clean ${popts[@]+"${popts[@]}"} 2>&1 >/dev/null)
                    code=$?
                fi
                ((code == 0)) && ok=1
                if ((ok)); then detail="page $a ($c) clean$again"
                else
                    why=$(grep -E 'FAIL|did not draw|error|no tag' <<<"$got" | head -4 | sed 's/^page [^ ]* //' | tr '\n' ';')
                    # 2026-12-06: twice red with an empty reason under load (page.mjs ended otherwise): its last lines and exit code
                    [[ -n $why ]] || why="exit $code: $(tail -3 <<<"$got" | tr '\n' ';' | cut -c1-400)"
                    detail="page $a ($c): $why"
                fi ;;
            page_value)
                # a value read off the drawn page against the server's number (page.mjs --value), with d a readings
                # file (or -): replayed as the desk's live part, judged reading by reading
                fetch_c "$b" "$work/$i/states"
                args=''
                for k in $e; do args="$args --value $k"; done
                if [[ $d != - && -n $d ]]; then fetch_c "$d" "$work/$i/replay.jsonl"; args="$args --replay $work/$i/replay.jsonl"; fi
                got=$(node "$here/page.mjs" --states "$work/$i/states" "$a" --lang "$c" $args ${popts[@]+"${popts[@]}"} 2>&1 >/dev/null)
                code=$?
                ((code == 0)) && ok=1
                printf '%s\n' "$got" > "$local_dir/$n.value-$i.txt"
                detail="page $a ($c): $(grep -E '(ok  |FAIL) value|did not draw|error|no tag' <<<"$got" | tail -2 | sed 's/^page [^ ]* //' | tr '\n' ';') ($n.value-$i.txt)" ;;
            page_truth)
                # INV-TRUTH: the look's pages against the server's truth read at the same look (truth.mjs)
                fetch_c "$a" "$work/$i/look"
                got=$(node "$here/truth.mjs" --look "$work/$i/look" --lang "${b:-en}" ${ltree:+--tree "$ltree"} 2>&1)
                code=$?
                ((code == 0)) && ok=1
                printf '%s\n' "$got" > "$local_dir/$n.truth-$i.txt"
                if ((ok)); then detail="$(tail -1 <<<"$got") ($n.truth-$i.txt)"
                else detail="$(grep -E '^FAIL|did not draw|truth:' <<<"$got" | head -6 | tr '\n' ';' | cut -c1-900) ($n.truth-$i.txt)"; fi ;;
            *) detail="unknown check «$kind»" ;;
        esac
        detail=${detail//$'\n'/ }
        printf '%s\t%s\t%s\t%s\n' "$inv" "$kind" "$ok" "${detail//$'\t'/ }" > "$work/$i.res"
        ) </dev/null &
    done 3< "$pf"
    wait
    for ((j = 1; j <= i; j++)); do
        IFS=$'\t' read -r inv kind ok detail < "$work/$j.res" 2>/dev/null \
            || { inv=$(sed -n "${j}p" "$pf" | cut -f1) kind=$(sed -n "${j}p" "$pf" | cut -f2) ok=0 detail="the check did not end"; }
        echo "- $inv $kind: $( ((ok)) && echo green || echo '**red**') - $detail" >> "$local_dir/$n.md"
        ((ok)) || macred="${macred:+$macred,}$inv"
    done
    rm -rf "$work"
    # the result: mac done, the Mac's invariants out of «pending», a red one into «red» (a green verdict turns red)
    macs=$(cut -f1 "$pf" | sort -u)
    pend=$(rkey "$rf" pending | tr ',' '\n' | grep -vxF -e "$macs" | paste -sd, -)
    setkey "$rf" pending "$pend"
    setkey "$rf" mac done
    if [[ -n $macred ]]; then
        red=$(rkey "$rf" red)
        setkey "$rf" red "${red:+$red,}$macred"
        if [[ $(rkey "$rf" verdict) == green ]]; then setkey "$rf" verdict red; reds=$((reds + 1)); fi
    fi
    # back to the VM's report folder too: the next pull would put its older copies over them
    rsync -a -e "$SSH" "$local_dir/$n.md" "$rf" "$alias:$OUT/" 2>/dev/null
    say "$n: Mac-side checks $([[ -n $macred ]] && echo "red ($macred)" || echo green)"
}
mac_checks() { local pf; pull; for pf in "$local_dir"/*.pending; do mac_check "$pf"; done; }

# a `# run-late: <n>` scenario (run-local.sh lists them last): on a fresh base, whatever ran before it
late() { local f=$here/$1.sh; [[ -f $f ]] || f=$here/$1-pre.sh; sed -n '1,30p' "$f" 2>/dev/null | grep -q '^# run-late: *[0-9]'; }
reds=0 base_failed=0 ran=0
for spec in $names; do
    n=${spec%%:*}
    want=$(sc_profile "$n")
    if ((reset && ran)) && [[ $want != "$(server_profile)" ]] && ! late "$n"; then
        say "$n wants the base profile $want: the base reset first"
        base "$want" || { say "the base reset ($want) before $n failed - no further scenario runs on an unknown state"; base_failed=1; break; }
    fi
    if ((reset && ran)) && late "$n"; then
        say "$n runs late: the base reset first"
        base "$want" || { say "the base reset before $n failed - no further scenario runs on an unknown state"; base_failed=1; break; }
    fi
    ran=1
    if vm "test -f $TREE/tools/scenarios/$n-pre.sh -a -f $TREE/tools/scenarios/$n-post.sh"; then
        vm "bash $TREE/tools/scenarios/run-local.sh --one '$spec' --half pre $opts"
        pull
        # a pre half that was skipped (its needs unmet — a power cut without --powercut): no reboot, no post half
        if grep -q '^verdict=skipped' "$local_dir/$n.result" 2>/dev/null; then say "$n: the pre half was skipped — no reboot"; continue; fi
        # pre left the VM up (it noted reboot=1, or simply ended): the runner reboots it
        sleep 20
        if vm true 2>/dev/null; then
            say "$n: rebooting $host"
            vm 'nohup sh -c "sleep 2; /sbin/reboot" >/dev/null 2>&1 &' 2>/dev/null
        fi
        if ! wait_back; then
            say "$n: $host did not come back (ssh, array, agent) - stopping here"
            printf 'verdict=error\nwhy=the VM did not come back after the reboot\n' >> "$local_dir/$n.result"
            break
        fi
        say "$n: $host is back"
        sync_tree
        # the boot put the released plugin back (dev-sync lives in RAM): the code under test again before the post half
        if ((devsync)); then
            say "dev-sync on $host again (the boot put the released plugin back)"
            if ! dev_sync; then             # the second half would test the released plugin and call it this code's
                say "$n: dev-sync after the reboot failed - its second half isn't run, stopping here"
                printf 'verdict=error\nwhy=the code under test could not be installed again after the reboot\n' >> "$local_dir/$n.result"
                reds=$((reds + 1))
                break
            fi
        fi
        vm "mkdir -p $OUT" && rsync -a -e "$SSH" "$local_dir/" "$alias:$OUT/"
        vm "bash $TREE/tools/scenarios/run-local.sh --one '$spec' --half post $opts"
        code=$?
    else
        vm "bash $TREE/tools/scenarios/run-local.sh --one '$spec' $opts"
        code=$?
    fi
    mac_checks
    case $code in
        0|2) ;;
        1) reds=$((reds + 1)) ;;
        255) say "$n: the connection broke"; reds=$((reds + 1)) ;;
        *) reds=$((reds + 1))
           if ((!keep)) && ! base "$want"; then
               say "the base reset after $n failed - no further scenario runs on an unknown state"
               base_failed=1
               break
           fi ;;
    esac
done
pull


# the Mac-side checks not done yet (a scenario whose run broke off)
mac_checks

echo
bash "$here/run-local.sh" --summary "$local_dir"
sum=$?
say "reports in $local_dir ($(( (SECONDS - t_start) / 60 )) min)"
((sum == 0 && reds == 0 && !base_failed)) && exit 0
exit 1

#!/bin/bash
# The scenarios before a release (tools/release.sh step 6b, on the Mac): the desks the release touches, from the files
# changed since the last tag, and their scenarios of the pre-release set (quick.list) on Tower with the code under test.
#
#   bash tools/scenarios/prerelease.sh [--since <tag>] [--dry] [--only name[:arg],…] [--wait s] [--host2 <alias>] [--live <dir>]
#   bash tools/scenarios/prerelease.sh --desks            the changed files' desks, one a line (the files from git, or
#                                                         one a line on stdin with --desks -)
#   bash tools/scenarios/prerelease.sh --self-test        the mapping on invented file lists, quick.list checked
#
#   --since <tag>  the files changed between <tag> and HEAD (default: the last v* tag before HEAD); the working tree's
#                  changes (the release's version bump) don't count. USO_RELEASE_DIFF=<file> takes the file list from
#                  <file> instead (one path a line - an invented diff for a dry run).
#   --dry          says what would run (desks, scenarios, the estimate) - Tower is not contacted
#   --only         these scenarios instead of the desks' (a real run of the step by hand)
#   --wait s       how long to wait for Tower held by another run (default 1800)
#   --host2 <alias>  a second test VM beside Tower (uso-test3 or uso-test4 - run.sh's hosts; never USOPartner or nostromo):
#                  the scenarios split in two, both halves at once (below). Not reachable, held by another run, or none of
#                  the scenarios can run there: all on Tower, as without it (said)
#   --live <dir>   with --host2: each host's run.sh output into <dir>/<host>.out while it runs (tower.out, test3.out -
#                  default: a folder of its own, named at the start); printed here, a block a host, once both ended
#
# Which desks a changed file calls (one table: desks_of below):
#   agent/desks/<id>[-…].php, public/desks/<id>/…, tools/scenarios/<id>-….sh   <id>
#   backup/…  backup and restore     mediacache/… gather/…  jack     smartmover/…  moverelli
#   agent/lib/…  agent/*.php  src/…  public/assets/…  public/lang/…  public/*.php  plugin/…  the other files of
#   tools/scenarios/ (the helpers)                                              all («all quick»)
#   anything else (docs, tests, tools, monitoring, README …)                    none
# A desk without a scenario in quick.list (snapshot, logs …) is named and runs nothing.
#
# Then (not --dry): the Tower lock (tower-lock.sh: the Mac's lock and no other run on Tower, waited for at most --wait),
# `USO_RUN_TAG=prerelease run.sh tower --only <the scenarios> --dev-sync` (its own tree and report folder on Tower,
# reports in ~/Claude_USO/UnraidSecretaryOffice-briefs/scenarios/<date>/tower-prerelease/), and its last lines.
# With --host2 (release.sh: scen_host2 in its conf): which scenarios the second host can run is asked there - each
# scenario's `needs` line through lib.sh's own needs() on that host, what run-local.sh would skip there stays on Tower
# (test3, the plain server: only `needs any`/`docker`/… - `needs tower` means an apps server, Tower or test4). The ones it
# can run are shared out longest first onto the host with less to do (quick.list's seconds + ≈ 30 s of Mac-side checks
# each; Tower starts with the ones only it can run); each host keeps quick.list's order (the office-in-* installers last
# on each). Its lock (tower-lock.sh lock_take: a Mac lock of its own, .<name>.lock, and no run-local.sh there) is taken
# without waiting - held: all on Tower. Both run.sh at once (USO_RUN_TAG=prerelease on each: reports in
# scenarios/<date>/<host>-prerelease/), each into its --live file; when both ended, each host's output as a block, then
# one summary line over both («N scenarios: r red, p pending, s skipped, g green.», run-local.sh's own shape) and
# «prerelease: side by side: tower <m> min, test3 <m> min». --dry with --host2 asks the second host which it can run
# (read-only) and prints the split; Tower is still not contacted.
# Exit 0 nothing red, 1 something red, 2 wrong call, 3 nothing to run (no desk touched or none with scenarios),
# 4 Tower not reachable or held by another run past --wait.
set -u
here=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
repo=$(cd "$here/../.." && pwd)
QUICK=${USO_QUICK_LIST:-$here/quick.list}

# ------------------------------------------------------------------------------------------------- the mapping
desk_ids() { (cd "$repo/public/desks" 2>/dev/null && ls -d */ 2>/dev/null | tr -d /); }

# desks_of: paths on stdin → desk ids (and «all»), sorted, one a line
desks_of() {
    local p id ids
    ids=" $(desk_ids | tr '\n' ' ') office "
    while IFS= read -r p; do
        p=${p#./}
        case $p in
            '') ;;
            agent/desks/*.php) id=${p#agent/desks/}; id=${id%.php}; id=${id%%-*}
                               [[ $ids == *" $id "* ]] && echo "$id" || echo all ;;
            public/desks/*/*) id=${p#public/desks/}; id=${id%%/*}; echo "$id" ;;
            backup/*) echo backup; echo restore ;;
            mediacache/*|gather/*) echo jack ;;
            smartmover/*) echo moverelli ;;
            tools/scenarios/*.sh)
                id=${p#tools/scenarios/}; id=${id%%-*}
                if [[ ${p#tools/scenarios/} == *-* && $ids == *" $id "* ]]; then echo "$id"; else echo all; fi ;;
            tools/scenarios/*) echo all ;;
            agent/lib/*|agent/*.php|src/*|public/assets/*|public/lang/*|public/*.php|plugin/*) echo all ;;
            *) ;;
        esac
    done | sort -u
}

# quick_names <desk …|all>: the pre-release scenarios for these desks, in quick.list's order
# (name<TAB>seconds<TAB>tower when the line's 4th word says it stays on Tower)
quick_names() {
    local want=" $* " name desks secs only d hit
    while read -r name desks secs only; do
        [[ -z $name || $name == \#* ]] && continue
        hit=0
        if [[ $want == *" all "* ]]; then hit=1
        else for d in ${desks//,/ }; do [[ $want == *" $d "* ]] && hit=1; done; fi
        ((hit)) && printf '%s\t%s\t%s\n' "$name" "${secs:-0}" "${only:-}"
    done < "$QUICK"
}

changed_files() {
    if [[ -n ${USO_RELEASE_DIFF:-} ]]; then
        cat "$USO_RELEASE_DIFF" || return 2
    else
        git -C "$repo" diff --name-only "$since" HEAD || return 2
    fi
}

# ------------------------------------------------------------------------------------------ two hosts (--host2)
# run.sh's host for an ssh alias (only these three: USOPartner and nostromo are none of them)
host_name() { case $1 in uso-test) echo tower ;; uso-test3) echo test3 ;; uso-test4) echo test4 ;; *) return 1 ;; esac; }

# needs_met <alias> <name…>: the names whose `needs` line that host meets, one a line - lib.sh's own needs() asked there
# (what run-local.sh would skip there is not named); exit as ssh's
needs_met() {
    local alias=$1 n f; shift
    { cat "$here/lib.sh"
      echo '_facts >/dev/null 2>&1'
      for n; do
          f=$here/$n.sh; [[ -f $f ]] || f=$here/$n-pre.sh
          printf 'needs %s >/dev/null 2>&1 && echo %q\n' "$(sed -n 's/^needs \([a-z0-9 ]*\).*/\1/p' "$f" 2>/dev/null | head -1)" "$n"
      done; } | ssh -o BatchMode=yes -o ConnectTimeout=10 "$alias" bash -s 2>/dev/null
}

# The Mac-side checks after each scenario (run.sh mac_check: ~17 page drawings + the truth look, side by side since
# 2026-12-05 - one after another they took ~2 min a scenario: Tower 92 min for 33 in that day's rehearsal): ≈ 30 s
MAC_S=${USO_MAC_S:-30}

# split_list <host2> <names it can run, one a line>: $list (name<TAB>seconds[<TAB>tower], quick.list's order) as
# <host><TAB>name<TAB>seconds, the order kept - the ones only Tower can run (or quick.list keeps there) on Tower, the others longest first onto the
# host with less to do (each counted as its seconds + $MAC_S of Mac-side checks; a tie stays on Tower)
split_list() {
    awk -F'\t' -v h2="$1" -v mac="$MAC_S" -v ok="$(tr '\n' ',' <<<"$2")" '
        BEGIN { m = split(ok, a, ","); for (i = 1; i <= m; i++) if (a[i] != "") can[a[i]] = 1 }
        NF { n++; name[n] = $1; secs[n] = $2 + 0; w[n] = secs[n] + mac; host[n] = "tower"
             if (($1 in can) && $3 != "tower") flex[n] = 1; else load1 += w[n] }
        END {
            while (1) {
                best = 0
                for (i = 1; i <= n; i++) if (flex[i] && (best == 0 || w[i] > w[best])) best = i
                if (best == 0) break
                delete flex[best]
                if (load2 < load1) { host[best] = h2; load2 += w[best] } else load1 += w[best]
            }
            for (i = 1; i <= n; i++) printf "%s\t%s\t%s\n", host[i], name[i], secs[i]
        }'
}

# real_io <alias>: the host's real disks (array data disks that rotate and aren't QEMU's - lib.sh _real_hdd) as
# «<dev> <reads> <writes>» from /sys/block/<dev>/stat, one a line (test3: its two 16 TB disks, which sleep only
# through nostromo - a scenario must never reach them)
real_io() {
    ssh -o BatchMode=yes -o ConnectTimeout=10 "$1" bash -s <<'EOF' 2>/dev/null
for dev in $(awk -F'"' 'function out(){if (r=="1" && t=="Data" && d!="") print d} /^\[/{out(); d=t=r=""} /^device=/{d=$2}
    /^type=/{t=$2} /^rotational=/{r=$2} END{out()}' /var/local/emhttp/disks.ini); do
    grep -qi qemu "/sys/block/$dev/device/model" 2>/dev/null && continue
    awk -v d="$dev" '{print d, $1, $5}' "/sys/block/$dev/stat"
done
EOF
}

# sum_line <file…>: run-local.sh's summary lines («N scenarios: r red, p pending, s skipped, g green.») added up
sum_line() {
    local f
    for f; do grep -E '^[0-9]+ scenarios: ' "$f" 2>/dev/null | tail -n 1; done | awk '
        { t += $1; r += $3; p += $5; s += $7; g += $9 }
        END { if (NR) printf "%d scenarios: %d red, %d pending, %d skipped, %d green.\n", t, r, p, s, g }'
}

# ----------------------------------------------------------------------------------------------- the self-test
self_test() {
    local fails=0 got want n desks secs total=0 sc=$here f
    check() {   # check <label> <want> <paths…>: desks_of on the paths is want (space-separated)
        local label=$1 want=$2; shift 2
        got=$(printf '%s\n' "$@" | desks_of | tr '\n' ' ' | sed 's/ $//')
        if [[ $got == "$want" ]]; then echo "ok   $label: $got"
        else echo "FAIL $label: «$got», expected «$want»"; fails=$((fails + 1)); fi
    }
    check 'a desk file'       'moverelli'          agent/desks/moverelli.php
    check 'a desk part file'  'restore'            agent/desks/restore-drill.php
    check 'the page'          'jack snapshot'      public/desks/jack/desk.js public/desks/snapshot/lang/de.json
    check 'the engine'        'backup restore'     backup/backup.sh backup/lib/common.sh
    check 'tools of desks'    'jack moverelli'     mediacache/mediacache.py gather/gather.sh smartmover/mover.sh
    check 'shared code'       'all'                agent/lib/util.php
    check 'the web side'      'all'                src/api.php
    check 'the plugin'        'all'                plugin/scripts/agent.sh
    check 'office strings'    'all'                public/lang/de.json
    check 'a scenario'        'backup'             tools/scenarios/backup-kp-orphans-delete.sh
    check 'an office one'     'office'             tools/scenarios/office-smoke-refresh.sh
    check 'a helper'          'all'                tools/scenarios/lib.sh
    check 'docs and tests'    ''                   README.md docs/GUIDE.md tests/run.php tools/release.sh monitoring/grafana-dashboard.json
    check 'mixed'             'backup cleanup restore' backup/setup.sh public/desks/cleanup/desk.js docs/DEVELOPMENT.md
    check 'unknown desk file' 'all'                agent/desks/newdesk.php
    # quick_names: the desks' and all
    got=$(quick_names jack | cut -f1 | tr '\n' ' ')
    [[ $got == 'moverelli-jk-list-missing-norun-run moverelli-jk-list-pending-run moverelli-jk-hired-list-run moverelli-sz-jack-run jack-jk-trial-then-real-list ' ]] && echo "ok   jack's set: $got" \
        || { echo "FAIL jack's set: «$got»"; fails=$((fails + 1)); }
    got=$(quick_names snapshot logs | wc -l | tr -d ' ')
    [[ $got == 0 ]] && echo "ok   desks without scenarios: none" || { echo "FAIL desks without scenarios: $got"; fails=$((fails + 1)); }
    # the split onto a second host (--host2): only what it can run goes there, longest first onto the host with less
    # to do, each host in the list's order; the whole set of quick.list with test3's needs of 2026-12-04
    local lst can sp
    lst=$(printf 'a-tower\t300\nb-flex\t200\nc-flex\t100\nd-tower\t50\ne-flex\t40\noffice-in-x\t30\n')
    sp=$(split_list test3 "$(printf 'b-flex\nc-flex\ne-flex\noffice-in-x\n')" <<<"$lst" | awk -F'\t' '{printf "%s:%s ", $2, $1}')
    [[ $sp == 'a-tower:tower b-flex:test3 c-flex:test3 d-tower:tower e-flex:test3 office-in-x:tower ' ]] \
        && echo "ok   the split: what only Tower can run stays there, the rest balanced, the order kept" \
        || { echo "FAIL the split: «$sp»"; fails=$((fails + 1)); }
    sp=$(split_list test3 '' <<<"$lst" | cut -f1 | sort -u | tr '\n' ' ')
    [[ $sp == 'tower ' ]] && echo "ok   the split: nothing it can run - all on Tower" || { echo "FAIL the split with none: «$sp»"; fails=$((fails + 1)); }
    lst=$(quick_names all)
    can=$(grep -l -E '^needs (any|docker|zfs)( docker| zfs)* *$' $(cut -f1 <<<"$lst" | sed "s|^|$sc/|; s|$|.sh|") | xargs -n1 basename | sed 's/\.sh$//')
    sp=$(split_list test3 "$can" <<<"$lst")
    got=$(awk -F'\t' -v mac="$MAC_S" '{w[$1] += $3 + mac} END {print "x", int(w["tower"] / 60), int(w["test3"] / 60)}' <<<"$sp")
    [[ $(grep -c . <<<"$sp") == $(grep -c . <<<"$lst") ]] && [[ $(awk -F'\t' '$1 == "test3"' <<<"$sp" | cut -f2 | grep -cvxF "$can") == 0 ]] \
        && echo "ok   the split of quick.list (test3's needs): every scenario once, test3 only what it can run (tower ≈ $(cut -d' ' -f2 <<<"$got") min, test3 ≈ $(cut -d' ' -f3 <<<"$got") min)" \
        || { echo "FAIL the split of quick.list: $sp"; fails=$((fails + 1)); }
    # quick.list: every name a single scenario file, not nightly, desks real, the office-in-* last, the total
    while read -r n desks secs only; do
        [[ -z $n || $n == \#* ]] && continue
        f=$sc/$n.sh
        if [[ ! -f $f ]]; then echo "FAIL quick.list: no scenario $n.sh (reboot halves or gone)"; fails=$((fails + 1)); continue; fi
        if head -5 "$f" | grep -qw nightly; then echo "FAIL quick.list: $n is marked nightly"; fails=$((fails + 1)); fi
        for d in ${desks//,/ }; do
            [[ " $(desk_ids | tr '\n' ' ') office " == *" $d "* ]] || { echo "FAIL quick.list: $n names desk «$d»"; fails=$((fails + 1)); }
        done
        [[ $secs =~ ^[0-9]+$ ]] || { echo "FAIL quick.list: $n has no seconds"; fails=$((fails + 1)); secs=0; }
        [[ -z $only || $only == tower ]] || { echo "FAIL quick.list: $n's 4th word «$only» (only «tower»)"; fails=$((fails + 1)); }
        total=$((total + secs))
    done < "$QUICK"
    got=$(grep -v '^#' "$QUICK" | awk 'NF {print $1}' | tail -2 | tr '\n' ' ')
    [[ $got == office-in-*' 'office-in-*' ' ]] && echo "ok   the release installers last: $got" \
        || { echo "FAIL quick.list: the office-in-* scenarios are not last ($got)"; fails=$((fails + 1)); }
    if ((total <= 2700)); then        # 45 min since the three by size (2.0.3: 42 min in all; before: 40)
        echo "ok   quick.list all together ≈ $((total / 60)) min"
    else echo "FAIL quick.list ≈ $((total / 60)) min - more than 45"; fails=$((fails + 1)); fi
    # the dry run on an invented diff: what release.sh --dry shows
    local fake
    fake=$(mktemp "${TMPDIR:-/tmp}/uso-prerelease.XXXXXX")
    printf '%s\n' public/desks/restore/desk.js docs/GUIDE.md > "$fake"
    got=$(USO_RELEASE_DIFF=$fake bash "$here/prerelease.sh" --since v0.0.0 --dry 2>&1); n=$?
    if ((n == 0)) && grep -q '^prerelease: desks restore$' <<<"$got" && grep -q '^   restore-sh-renamed-files ' <<<"$got" \
        && ! grep -q 'backup-' <<<"$got"; then echo "ok   --dry on an invented diff (restore only)"
    else echo "FAIL --dry on an invented diff (exit $n):"; sed 's/^/     /' <<<"$got"; fails=$((fails + 1)); fi
    printf '%s\n' docs/GUIDE.md README.md > "$fake"
    USO_RELEASE_DIFF=$fake bash "$here/prerelease.sh" --since v0.0.0 --dry >/dev/null 2>&1; n=$?
    ((n == 3)) && echo "ok   --dry with only docs changed: nothing to run (3)" || { echo "FAIL docs only: exit $n, expected 3"; fails=$((fails + 1)); }
    # release.sh's own step 6b, cut out of it, with its helpers stubbed: --dry on the invented diff, --no-scenarios
    local step6b
    step6b=$(mktemp "${TMPDIR:-/tmp}/uso-prerelease-6b.XXXXXX")
    # (since 2026-11-14 its job runs in the background beside the click test and the suite: scen_job, then the block)
    { echo 'set -u -o pipefail; step() { echo "== [$1] $2"; }; ok() { echo "ok: $*"; }; red() { echo "RED: $*"; }; pred() { echo "RED: $*"; }'
      echo 'unbump() { :; }; remember() { :; }; taken() { echo "TAKEN"; }; taken_when=x taken_what=y h_scen=x dry_scen=0 scen_host2=""'
      echo 'par=$(mktemp -d "${TMPDIR:-/tmp}/uso-prerelease-par.XXXXXX"); mkdir -p "$par/scen"; scen_bg=0'
      echo 'last_tag=$(git describe --tags --abbrev=0 --match "v[0-9]*" HEAD 2>/dev/null); sc_args=(--since "$last_tag"); ((dry)) && sc_args+=(--dry)'
      sed -n '/^scen_job() {/,/^}/p' "$repo/tools/release.sh"
      echo '((no_scenarios)) || { scen_job; scen_bg=1; }'
      sed -n '/^step 6b /,/^# ------/p' "$repo/tools/release.sh" | sed '$d'
      echo 'rm -rf "$par"; echo "NOTE: $scen_note"'; } > "$step6b"
    printf '%s\n' smartmover/mover.sh > "$fake"
    got=$(cd "$repo" && dry=1 no_scenarios=0 USO_RELEASE_DIFF=$fake bash "$step6b" < /dev/null 2>&1)
    if grep -q '^ok: 6b scenarios (dry): [0-9]* scenario(s), ≈ [0-9]* min would run since v' <<<"$got" \
        && grep -q 'moverelli-sh-open-file-run' <<<"$got"; then echo "ok   release.sh --dry, step 6b on an invented diff (moverelli)"
    else echo "FAIL release.sh step 6b --dry:"; sed 's/^/     /' <<<"$got"; fails=$((fails + 1)); fi
    got=$(cd "$repo" && dry=1 no_scenarios=1 bash "$step6b" < /dev/null 2>&1)
    grep -q '^NOTE: !!! NO SCENARIOS' <<<"$got" && echo "ok   release.sh --no-scenarios: the loud line" \
        || { echo "FAIL release.sh --no-scenarios:"; sed 's/^/     /' <<<"$got"; fails=$((fails + 1)); }
    rm -f "$fake" "$step6b"
    echo
    ((fails == 0)) && { echo "prerelease self-test: all green"; return 0; }
    echo "prerelease self-test: $fails failed"
    return 1
}

# ------------------------------------------------------------------------------------------------------- main
since='' dry=0 only='' wait=1800 mode=run host2='' live=''
while (($#)); do
    case $1 in
        --since) since=${2:-}; shift 2 ;;
        --dry) dry=1; shift ;;
        --only) only=${2:-}; shift 2 ;;
        --wait) wait=${2:-1800}; shift 2 ;;
        --host2) host2=${2:-}; shift 2 ;;
        --live) live=${2:-}; shift 2 ;;
        --desks) mode=desks; shift; [[ ${1:-} == - ]] && { mode=desks-stdin; shift; } ;;
        --self-test) mode=selftest; shift ;;
        -h|--help) sed -n '2,45p' "$0"; exit 0 ;;
        *) echo "prerelease: unknown argument $1" >&2; exit 2 ;;
    esac
done
say() { echo "prerelease: $*"; }

case $mode in
    selftest) self_test; exit $? ;;
    desks-stdin) desks_of; exit 0 ;;
esac
if [[ -z $since && -z ${USO_RELEASE_DIFF:-} ]]; then
    since=$(git -C "$repo" describe --tags --abbrev=0 --match 'v[0-9]*' HEAD 2>/dev/null) \
        || { say "no tag before HEAD - name one with --since"; exit 2; }
fi
files=$(changed_files) || { say "the changed files since ${since:-?} could not be listed"; exit 2; }
desks=$(printf '%s\n' "$files" | desks_of | tr '\n' ' ' | sed 's/ $//')
if [[ $mode == desks ]]; then printf '%s\n' $desks; exit 0; fi

if [[ -n $only ]]; then
    list=$(printf '%s\n' ${only//,/ } | sed 's/$/	0/')
    say "by hand: ${only//,/ }"
else
    say "$(printf '%s\n' "$files" | sed '/^$/d' | wc -l | tr -d ' ') file(s) changed $( [[ -n ${USO_RELEASE_DIFF:-} ]] && echo "in $USO_RELEASE_DIFF (an invented diff)" || echo "since $since")"
    if [[ -z $desks ]]; then say "no desk touched (docs, tests, tools only) - no scenario to run"; exit 3; fi
    say "desks $desks"
    list=$(quick_names $desks)
    for d in $desks; do
        [[ $d == all ]] && continue
        [[ -n $(quick_names "$d") ]] || say "$d: no scenario in the pre-release set"
    done
    [[ -n $list ]] || { say "none of these desks has a pre-release scenario - nothing to run"; exit 3; }
fi
# the second host (--host2): which of these it can run, asked there; the split (Tower alone when it can't take any)
h2=''
if [[ -n $host2 ]]; then
    if ! h2=$(host_name "$host2") || [[ $h2 == tower ]]; then
        say "second host «$host2»: not a test VM of run.sh's (uso-test3, uso-test4) - all on Tower"; h2=''
    elif ! ssh -o BatchMode=yes -o ConnectTimeout=10 "$host2" true </dev/null 2>/dev/null; then
        say "second host $h2 ($host2) not reachable - all on Tower"; h2=''
    else
        can=$(needs_met "$host2" $(printf '%s\n' "$list" | cut -f1))
        if [[ -z $can ]]; then say "second host $h2: none of these scenarios can run there (their needs) - all on Tower"; h2=''; fi
    fi
fi
split=''
[[ -n $h2 ]] && split=$(split_list "$h2" "$can" <<<"$list")
[[ -n $h2 ]] && ! grep -q "^$h2	" <<<"$split" && { say "second host $h2: the split gives it nothing - all on Tower"; h2=''; split=''; }
# the estimate: each scenario's own seconds plus ≈ $MAC_S s of Mac-side checks after it — the base reset(s) on top
est=$(printf '%s\n' "$list" | awk -F'\t' -v mac="$MAC_S" '{s += $2 + mac} END {print int((s + 59) / 60)}')
if [[ -z $h2 ]]; then
    say "$(printf '%s\n' "$list" | wc -l | tr -d ' ') scenario(s)$( [[ -z $only ]] && echo ", ≈ $est min on Tower with the Mac-side checks (+ the base reset)"):"
    printf '%s\n' "$list" | awk -F'\t' '{printf "   %-48s %s\n", $1, ($2 > 0 ? "≈ " $2 " s" : "")}'
else
    say "$(printf '%s\n' "$list" | wc -l | tr -d ' ') scenario(s)$( [[ -z $only ]] && echo ", ≈ $est min one after another with the Mac-side checks (+ the base resets)") - on Tower and $h2 side by side:"
    printf '%s\n' "$split" | awk -F'\t' '{printf "   %-48s %-6s %s\n", $2, $1, ($3 > 0 ? "≈ " $3 " s" : "")}'
    say "split: $(printf '%s\n' "$split" | awk -F'\t' -v h2="$h2" -v mac="$MAC_S" '{n[$1]++; s[$1] += $3 + mac}
        END {printf "tower %d scenario(s) ≈ %d min, %s %d scenario(s) ≈ %d min", n["tower"], int((s["tower"] + 59) / 60), h2, n[h2], int((s[h2] + 59) / 60)}') ($h2 takes only what its needs allow)"
fi
if ((dry)); then
    if [[ -z $h2 ]]; then say "(dry, not run) USO_RUN_TAG=prerelease bash tools/scenarios/run.sh tower --only <these> --dev-sync"
    else say "(dry, not run) USO_RUN_TAG=prerelease bash tools/scenarios/run.sh tower --only <tower's> --dev-sync, and at once run.sh $h2 --only <$h2's> --dev-sync"; fi
    exit 0
fi

. "$here/tower-lock.sh"
lock2=''
trap 'tower_drop; [[ -n $lock2 ]] && lock_drop "$lock2"' EXIT
tower_take "prerelease $(git -C "$repo" rev-parse --short HEAD 2>/dev/null)" uso-test "$wait"
rc=$?
if ((rc != 0)); then say "Tower not free: $TOWER_WHY - not run"; exit 4; fi
# the second host's lock: taken without waiting - held by another run (a worker's, the nightly's): all on Tower
if [[ -n $h2 ]]; then
    lock2=$(host_lock "$host2")
    if ! lock_take "$lock2" "prerelease $(git -C "$repo" rev-parse --short HEAD 2>/dev/null) (second host)" "$host2" 0 >/dev/null; then
        say "second host $h2 not free: ${TOWER_WHY:-not reachable} - all on Tower"; lock2='' h2='' split=''
    fi
fi
# run.sh's exit as this script's: 0 green, 4 not reachable, 2 wrong call, anything else red
code_of() { case $1 in 0|2|4) echo "$1" ;; *) echo 1 ;; esac; }
if [[ -z $h2 ]]; then
    names=$(printf '%s\n' "$list" | cut -f1 | paste -sd, -)
    t0=$SECONDS
    USO_RUN_TAG=prerelease bash "$here/run.sh" tower --only "$names" --dev-sync
    rc=$?
    tower_drop
    say "run.sh ended $rc after $(( (SECONDS - t0) / 60 )) min"
    exit "$(code_of $rc)"
fi

# side by side: each host's run.sh into its own file, a line when one ends, then each as a block and the sum
ldir=${live:-$(mktemp -d "${TMPDIR:-/tmp}/uso-prerelease-live.XXXXXX")}
mkdir -p "$ldir" || { say "no folder $ldir for the live output"; exit 2; }
hosts=(tower "$h2")
for h in "${hosts[@]}"; do : > "$ldir/$h.out"; rm -f "$ldir/$h.rc" "$ldir/$h.took"; done
say "side by side - live: tail -f $ldir/tower.out $ldir/$h2.out"
io0=$(real_io "$host2")
pids=()
for h in "${hosts[@]}"; do
    names=$(awk -F'\t' -v h="$h" '$1 == h {print $2}' <<<"$split" | paste -sd, -)
    ( t=$SECONDS
      USO_RUN_TAG=prerelease bash "$here/run.sh" "$h" --only "$names" --dev-sync > "$ldir/$h.out" 2>&1 < /dev/null
      r=$?
      echo $(( SECONDS - t )) > "$ldir/$h.took"; echo "$r" > "$ldir/$h.rc" ) &
    pids+=($!)
done
said=()
while :; do
    left=0
    for h in "${hosts[@]}"; do
        if [[ -e $ldir/$h.rc ]]; then
            [[ " ${said[*]-} " == *" $h "* ]] || { say "$(date +%H:%M:%S) $h ended (run.sh $(cat "$ldir/$h.rc"), $(( $(cat "$ldir/$h.took" 2>/dev/null || echo 0) / 60 )) min)"; said+=("$h"); }
        else left=1; fi
    done
    ((left)) || break
    sleep 5
done
wait "${pids[@]}" 2>/dev/null
io1=$(real_io "$host2")
tower_drop; lock_drop "$lock2"; lock2=''
rc=0 times=()
for h in "${hosts[@]}"; do
    r=$(cat "$ldir/$h.rc" 2>/dev/null || echo 9) took=$(cat "$ldir/$h.took" 2>/dev/null || echo 0)
    echo
    say "---- $h: $(awk -F'\t' -v h="$h" '$1 == h' <<<"$split" | wc -l | tr -d ' ') scenario(s), run.sh ended $r after $((took / 60)) min"
    cat "$ldir/$h.out"
    times+=("$h $((took / 60)) min")
    c=$(code_of "$r")
    # the second host gone at its start (4): its scenarios ran nowhere - red, not «Tower not reachable»
    [[ $h != tower && $c == 4 ]] && { say "$h: not reachable at its start - its scenarios did not run"; c=1; }
    # the second host's real disks: any I/O on them while its scenarios ran is said loudly (not a red of the release -
    # a media server's own scan reads them too - but never meant)
    if [[ $h != tower && -n $io0 ]]; then
        io=$(join <(sort <<<"$io0") <(sort <<<"$io1") | awk '{r = $4 - $2; w = $5 - $3; if (r || w) printf "%s +%d reads +%d writes; ", $1, r, w}')
        if [[ -z $io ]]; then say "$h's real disks ($(cut -d' ' -f1 <<<"$io0" | paste -sd' ' -)): no I/O while its scenarios ran"
        else say "!!! $h's real disks had I/O while its scenarios ran: ${io%; } - which scenario reached them? (their reports above)"; fi
    fi
    case $c in 1) rc=1 ;; 2) ((rc == 1)) || rc=2 ;; 4) ((rc == 0)) && rc=4 ;; esac
done
echo
sum_line "$ldir/tower.out" "$ldir/$h2.out"
say "side by side: $(IFS=,; echo "${times[*]}" | sed 's/,/, /g')"
[[ -z $live ]] && rm -rf "$ldir"
exit "$rc"

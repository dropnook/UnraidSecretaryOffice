#!/bin/bash
# Sourced by tools/release.sh (and by tests/run.php's testRelease* tests): the parts of a release run that are worth a
# test of their own - the inputs' hashes, the state file, the click test's one retry.
#
#   rl_tree <repo>                      the tree hash of the working tree as it is (tracked and untracked files, .gitignore
#                                       respected) - git's own index is never touched (a throwaway one beside)
#   rl_hash <repo> <tree> <step> [word …]   a short hash of the step's input files in <tree> (rl_list) and the words
#                                       (the version a step runs with, the last tag …)
#   rl_list <repo> <tree> <step>        the step's input files (git ls-tree lines) - the table in tools/release.sh's head:
#                                       build, suite: all; clicks: public/ tests/ui/ tools/ui-* src/; scenarios: all but docs/
#   rl_state_get <file> <step> <hash>   «<when><TAB><what>» of the step's line when it was green with that hash, else 1
#   rl_state_put <file> <step> <hash> <result> <what>   the step's line replaced (one a step, the file rewritten whole)
#   rl_clicks <dir> [args …]            the click test with its one retry: <dir>/out (all it printed), <dir>/rc (0 green,
#                                       1 red, 3 not run), <dir>/summary, <dir>/flaky («flaky: <page> (<theme> <width>)»
#                                       lines). The command: USO_UI_CLICKS (default «bash tools/ui-clicks.sh»).
#                                       USO_RELEASE_FLAKY=<route> forces one page of <route> red in the first run only
#                                       (green on the retry: the flaky path); <route>:twice in both (red twice).
#   rl_gdb_assets <jack-gdb.php>        Jack Streamer's gdb: the files every release carries - one line each, «<file>
#                                       <bytes> <sha256> <from>», read from JACK_GDB_PKGS (the packages the plugin fetches
#                                       from the release) and JACK_GDB_SOURCES (their sources) - the pins live there only
#   rl_gdb_get <dir> <file> <bytes> <sha256> <from>   that file in <dir> exactly as pinned: there already (size and
#                                       SHA-256), else fetched - from <from> (https), else from an earlier release that has
#                                       it (gh release download) - into <file>.part, checked, renamed; a wrong one removed.
#                                       Exit 0: there; 1: not (why on stderr)
#   rl_gdb_attach <tag> <dir> <jack-gdb.php> [dry]   every one on the release <tag>: there with its size - left as it
#                                       is (idempotent: a second run uploads nothing); missing or of another size - got
#                                       (rl_gdb_get), then `gh release upload <tag> <file> --clobber` (dry: said, not
#                                       uploaded). One line each: «ok», «up» or «RED»; exit 1 when one is not there afterwards
#                                       (dry: when one can't be got)
#   rl_dead_hash <repo> <tree> [<test tree>]   the inputs of the test «server dead» (tools/scenarios/dead.sh): the code it runs, from
#                                       <tree> (all but docs/, tests/, tools/), and the test itself from <test tree> (default: the
#                                       same; tools/scenarios/ without its README, tests/ui/)
#   rl_dead_put <run folder> <hash> <when> <exit> <commit> <quiet> <shape> <what>   the run's result, one line in <run folder>/result.tsv. dead.sh
#                                       writes it at the start (exit 2: not ended) and at its very end; quiet: undisturbed | disturbed | unknown. <shape>: the
#                                       rule shape 1-4, or the leg (usb-kopia, usb-files) when the copies lay on the USB disk
#   rl_dead_last <runs folder> <hash> <shape>   the newest run's result with these inputs and this rule shape («<folder><TAB><its
#                                       line>»), whatever it was; 1: none
#   rl_dead_day                         the rule shape a run takes when none is named: 1-4, another one each day
#   rl_dead_needs <x.y.z>               what a release needs: «all» rule shapes (x.y.0) or «one», «vm» (from 2.0.0 on a VM must
#                                       have been started) or «offer» (a run that only looked at the VMs' offer is enough: said in the last lines),
#                                       and «usb» (from 2.0.0 on: both legs with the USB disk too, each once) or «s3»
#   rl_dead_good <line of rl_dead_last> <vm|offer>   did that run pass, undisturbed, with what is needed? 1: no, the reason in RL_WHY
#   rl_dead <runs folder> <hash> <take 1|0> <all|one> <vm|offer> <usb|s3> <command …>   release.sh's step 6c: of each rule shape, and of
#                                       each leg with the disk, the newest run with these inputs counts. Run again (<command …> <shape>:
#                                       dead.sh all <commit> <shape>, or … --leg <leg>) is each whose newest run did not pass, and what is
#                                       needed and was never run; the first that does not pass ends it. Exit 0: all passed; 1: red; 2: no verdict, disturbed or not enough; 3: a server is
#                                       not back. Only 0 lets a release through. RL_DEAD says it in a line, RL_DEAD_TAKEN is 1 when nothing ran
#
# The state file (tools/release.sh: <notes_dir>/releases/<x.y.z>.state, beside the log), one line a step:
#   <step><TAB><inputs hash><TAB><YYYY-MM-DD HH:MM:SS><TAB>green|red<TAB><what it said>

rl_sha() {
    if command -v shasum >/dev/null 2>&1; then shasum -a 256; else sha256sum; fi | cut -c1-16
}

rl_tree() {
    local repo=$1 gd tmp tree
    gd=$(git -C "$repo" rev-parse --absolute-git-dir 2>/dev/null) || return 1
    tmp=$(mktemp -d "${TMPDIR:-/tmp}/uso-release-index.XXXXXX") || return 1
    # the real index copied: its stat data spares hashing every unchanged file again
    [[ -f $gd/index ]] && cp "$gd/index" "$tmp/index"
    if GIT_INDEX_FILE=$tmp/index git -C "$repo" add -A . >/dev/null 2>&1; then
        tree=$(GIT_INDEX_FILE=$tmp/index git -C "$repo" write-tree 2>/dev/null)
    fi
    rm -rf "$tmp"
    [[ -n ${tree:-} ]] && echo "$tree"
}

rl_list() {
    git -C "$1" ls-tree -r "$2" | awk -F'\t' -v s="$3" '
        s == "clicks"    { if ($2 ~ /^(public|tests\/ui|src)\// || $2 ~ /^tools\/ui-/) print; next }
        s == "scenarios" { if ($2 !~ /^docs\//) print; next }
        s == "dead"      { if ($2 !~ /^(docs|tests|tools)\//) print; next }
        s == "dead-test" { if ($2 ~ /^(tools\/scenarios|tests\/ui)\// && $2 != "tools/scenarios/README.md") print; next }
        s == "build" || s == "suite" { print; next }
        { exit 1 }'
}

rl_hash() {
    local repo=$1 tree=$2 step=$3 list
    shift 3
    list=$(rl_list "$repo" "$tree" "$step") || return 1
    [[ -n $list ]] || return 1
    { printf '%s\n' "$list"; printf 'word %s\n' "$@"; } | rl_sha
}

rl_state_get() {
    local file=$1 step=$2 hash=$3 line
    [[ -r $file ]] || return 1
    line=$(awk -F'\t' -v s="$step" '$1 == s' "$file" | tail -n 1)
    [[ -n $line ]] || return 1
    IFS=$'\t' read -r _ h when result what <<<"$line"
    [[ $h == "$hash" && $result == green ]] || return 1
    printf '%s\t%s\n' "$when" "$what"
}

rl_state_put() {
    local file=$1 step=$2 hash=$3 result=$4 what=${5//$'\t'/ } tmp
    what=${what//$'\n'/ }
    tmp=$(mktemp "$file.XXXXXX") || return 1
    { [[ -r $file ]] && awk -F'\t' -v s="$step" '$1 != s' "$file"
      printf '%s\t%s\t%s\t%s\t%s\n' "$step" "$hash" "$(date '+%Y-%m-%d %H:%M:%S')" "$result" "$what"; } > "$tmp"
    mv "$tmp" "$file"
}

# «<page> (<theme> <width>)» from «route|page|theme|width» lines; a page drawn once for all (width 0: «first start»
# in both themes, «restore» as «stale job») without the 0
RL_PAGE_AWK='function page(p, t, w) { return w == 0 ? (t == "both" ? p " (both themes)" : p " (" t ")") : p " (" t " " w ")" }'

rl_clicks() {
    local d=$1 cmd=${USO_UI_CLICKS:-bash tools/ui-clicks.sh} force=${USO_RELEASE_FLAKY:-} f1='' f2='' rc rc2 failed routes
    shift
    mkdir -p "$d" && : > "$d/flaky"
    if [[ -n $force ]]; then f1=${force%%:*}; [[ $force == *:twice ]] && f2=$f1; fi
    UC_FORCE_FAIL=$f1 $cmd "$@" > "$d/first" 2>&1
    rc=$?
    { echo "\$ bash tools/ui-clicks.sh $*${f1:+   (USO_RELEASE_FLAKY: one page of $f1 forced red)}"; cat "$d/first"; } > "$d/out"
    grep -E '^ui clicks:' "$d/first" | tail -n 1 > "$d/summary"
    if ((rc == 1)); then
        failed=$(sed -n 's/^ui clicks failed: //p' "$d/first")
        if [[ -z $failed ]]; then
            echo "(no «ui clicks failed:» line - nothing to run again)" >> "$d/out"
        else
            routes=$(cut -d'|' -f1 <<<"$failed" | sort -u | paste -sd, -)
            { echo; echo "\$ bash tools/ui-clicks.sh --only $routes   (once more: the red page(s) alone)${f2:+   (USO_RELEASE_FLAKY: forced red again)}"; } >> "$d/out"
            UC_FORCE_FAIL=$f2 $cmd --only "$routes" > "$d/second" 2>&1
            rc2=$?
            cat "$d/second" >> "$d/out"
            if ((rc2 == 0)); then
                rc=0
                awk -F'|' "$RL_PAGE_AWK"' {print "flaky: " page($2, $3, $4)}' <<<"$failed" > "$d/flaky"
                printf '%s (%s page(s) red once, green again alone - flaky)\n' \
                    "$(cat "$d/summary")" "$(wc -l < "$d/flaky" | tr -d ' ')" > "$d/summary"
            else
                printf '%s; red again alone: %s\n' "$(cat "$d/summary")" \
                    "$(sed -n 's/^ui clicks failed: //p' "$d/second" | awk -F'|' "$RL_PAGE_AWK"' {printf "%s%s", (NR > 1 ? ", " : ""), page($2, $3, $4)}')" > "$d/summary"
            fi
        fi
    fi
    rm -f "$d/first" "$d/second"
    echo "$rc" > "$d/rc"
    return "$rc"
}

# -------------------------------------------------------------------------------------------------- «server dead» (step 6c)
rl_dead_hash() {
    local a b
    a=$(rl_hash "$1" "$2" dead) && b=$(rl_hash "$1" "${3:-$2}" dead-test) || return 1
    printf '%s %s\n' "$a" "$b" | rl_sha
}

rl_dead_put() {
    local d=$1 what=${8//$'\t'/ } tmp
    what=${what//$'\n'/ }
    tmp=$(mktemp "$d/.result.XXXXXX") || return 1
    printf '%s\t%s\t%s\t%s\t%s\t%s\t%s\n' "$2" "$3" "$4" "$5" "$6" "$7" "$what" > "$tmp" && mv "$tmp" "$d/result.tsv"
}

rl_dead_last() {
    local f h when res commit quiet shape what best='' got=''
    [[ -n $2 ]] || return 1
    for f in "$1"/*/result.tsv; do
        [[ -r $f ]] || continue
        IFS=$'\t' read -r h when res commit quiet shape what < "$f"
        [[ $h == "$2" && $shape == "$3" ]] || continue
        [[ -z $best || ! $when < $best ]] && { best=$when; got="${f%/result.tsv}"$'\t'"$(head -n 1 "$f")"; }
    done
    [[ -n $got ]] && printf '%s\n' "$got"
}

rl_dead_day() { echo $((10#$(date +%j) % 4 + 1)); }

rl_dead_needs() {
    local a b c; IFS=. read -r a b c <<<"$1"
    echo "$([[ $c == 0 ]] && echo all || echo one) $((( 10#$a >= 2 )) && echo vm usb || echo offer s3)"
}

rl_dead_good() {
    local dir h when res commit quiet shape what
    RL_WHY='never run with this code'
    [[ -n $1 ]] || return 1
    IFS=$'\t' read -r dir h when res commit quiet shape what <<<"$1"
    if [[ $res != 0 ]]; then RL_WHY="exit $res, $what ($dir)"
    elif [[ $quiet != undisturbed ]]; then RL_WHY="$quiet by others' tests on the old server, so it does not count: again ($dir)"
    elif [[ $what == 'GREEN: '* || ( $what == 'GREEN, VM OFFER ONLY: '* && $2 == offer ) ]]; then RL_WHY="${what%%: *} ($when, $dir)"; return 0
    elif [[ $what == 'GREEN, VM OFFER ONLY: '* ]]; then RL_WHY="no VM was started, and from 2.0.0 on that is not enough: dead.sh vm-disk, then again ($dir)"
    else RL_WHY="its last word is no pass: $what ($dir)"; fi
    return 1
}

rl_dead() {
    local runs=$1 hash=$2 take=$3 shapes=$4 vm=$5 legs=$6 s n was now rc good='' todo='' why='' day
    shift 6
    RL_DEAD='' RL_DEAD_TAKEN=0
    [[ -n $hash ]] || { RL_DEAD='no hash of its inputs: nothing can be proved for this code'; return 2; }
    [[ $shapes == one || $shapes == all ]] && [[ $vm == vm || $vm == offer ]] && [[ $legs == usb || $legs == s3 ]] || { RL_DEAD='it is not said what is needed'; return 2; }
    day=$(rl_dead_day)
    for s in 1 2 3 4; do
        was=$(rl_dead_last "$runs" "$hash" "$s")
        if rl_dead_good "$was" "$vm"; then
            if ((take)); then good="$good${good:+; }rule $s: $RL_WHY"; elif [[ $shapes == all ]]; then todo="$todo $s" why="$why${why:+; }rule $s: once more"; fi
        elif [[ -n $was || $shapes == all ]]; then todo="$todo $s" why="$why${why:+; }rule $s: $RL_WHY"; fi
    done
    [[ -z $todo$good ]] && todo=" $day" why="rule $day: $( ((take)) && echo 'never run with this code' || echo 'once more')"
    [[ $legs == s3 ]] || for s in usb-kopia usb-files; do
        if rl_dead_good "$(rl_dead_last "$runs" "$hash" "$s")" "$vm" && ((take)); then good="$good${good:+; }$s: $RL_WHY"
        else todo="$todo $s" why="$why${why:+; }$s: $([[ $RL_WHY == GREEN* ]] && echo 'once more' || echo "$RL_WHY")"; fi
    done
    [[ -z $todo ]] && { RL_DEAD=$good RL_DEAD_TAKEN=1; return 0; }
    (($#)) || { RL_DEAD=$why; return 2; }
    for s in $todo; do
        was=$(rl_dead_last "$runs" "$hash" "$s")
        if [[ $s == usb-* ]]; then n=$s; "$@" --leg "$s" < /dev/null; else n="rule $s"; "$@" "$s" < /dev/null; fi
        rc=$?
        now=$(rl_dead_last "$runs" "$hash" "$s")
        if [[ -z $now || $now == "$was" ]]; then RL_DEAD="$n: it ended with $rc and left no result for this code"; ((rc == 0)) && rc=2
        elif rl_dead_good "$now" "$vm" && ((rc == 0)); then
            good="$good${good:+; }$n: $RL_WHY"
            [[ $(cut -f4 <<<"$was") == 1 ]] && good="$good - BUT RED BEFORE with the same inputs: $(cut -f1 <<<"$was")"
            continue
        else RL_DEAD="$n: $RL_WHY"; ((rc == 0)) && rc=2; fi
        case $rc in 1|3) return "$rc" ;; *) return 2 ;; esac
    done
    RL_DEAD=$good
    return 0
}

# ----------------------------------------------------------------------------------------- Jack Streamer's gdb assets
rl_sha256() {
    if command -v shasum >/dev/null 2>&1; then shasum -a 256 "$1"; else sha256sum "$1"; fi | cut -d' ' -f1
}

rl_gdb_assets() {
    sed -nE "s/^ *\['file' => '([A-Za-z0-9._+-]+)', 'bytes' => ([0-9]+), 'sha256' => '([0-9a-f]{64})', 'from' => '(https:[^' ]+)'.*/\1 \2 \3 \4/p" "$1"
}

# rl_gdb_ok <path> <bytes> <sha256>: a plain file of exactly that size and SHA-256
rl_gdb_ok() {
    [[ -f $1 && ! -L $1 ]] && [[ "$(wc -c < "$1" | tr -d ' ')" == "$2" ]] && [[ "$(rl_sha256 "$1")" == "$3" ]]
}

rl_gdb_get() {
    local dir=$1 file=$2 bytes=$3 sha=$4 from=$5 part tag
    mkdir -p "$dir" || { echo "rl_gdb_get: cannot create $dir" >&2; return 1; }
    rl_gdb_ok "$dir/$file" "$bytes" "$sha" && return 0
    part="$dir/$file.part"
    rm -f "$part"
    if curl -fsSL --proto '=https' --max-redirs 5 --retry 2 --connect-timeout 20 -o "$part" "$from" && rl_gdb_ok "$part" "$bytes" "$sha"; then
        mv -f "$part" "$dir/$file"
        return 0
    fi
    [[ -f $part ]] && echo "rl_gdb_get: $file from $from is not the pinned one (size/SHA-256) - removed" >&2
    rm -f "$part"
    # gone from Slackware's tree (a newer gdb there): an earlier release of ours has it
    for tag in $(gh release list --limit 30 --json tagName --jq '.[].tagName' 2>/dev/null); do
        if gh release download "$tag" -p "$file" -O "$part" >/dev/null 2>&1 && rl_gdb_ok "$part" "$bytes" "$sha"; then
            mv -f "$part" "$dir/$file"
            echo "rl_gdb_get: $file taken from the release $tag (not at $from any more)" >&2
            return 0
        fi
        rm -f "$part"
    done
    echo "rl_gdb_get: $file not got as pinned - neither from $from nor from an earlier release" >&2
    return 1
}

rl_gdb_attach() {
    local tag=$1 dir=$2 src=$3 dry=${4:-} have line file bytes sha from bad=0 n=0
    line=$(rl_gdb_assets "$src")
    [[ -n $line ]] || { echo "RED no gdb asset lines in $src"; return 1; }
    have=$(gh release view "$tag" --json assets --jq '.assets[] | "\(.name) \(.size)"' 2>/dev/null)
    while read -r file bytes sha from; do
        n=$((n + 1))
        if grep -qxF "$file $bytes" <<<"$have"; then
            echo "ok $file ($bytes bytes) on $tag"
            continue
        fi
        if ! rl_gdb_get "$dir" "$file" "$bytes" "$sha" "$from"; then
            echo "RED $file: not got as pinned (SHA-256 $sha) - not attached"
            bad=1
            continue
        fi
        if [[ -n $dry ]]; then
            echo "up $file ($bytes bytes): would be uploaded to $tag (dry: not done)"
        elif gh release upload "$tag" "$dir/$file" --clobber >/dev/null 2>&1 \
            && gh release view "$tag" --json assets --jq '.assets[] | "\(.name) \(.size)"' 2>/dev/null | grep -qxF "$file $bytes"; then
            echo "up $file ($bytes bytes) uploaded to $tag"
        else
            echo "RED $file: gh release upload $tag failed (or the asset has another size afterwards)"
            bad=1
        fi
    done <<<"$line"
    (( n > 0 )) || { echo "RED no gdb assets read from $src"; return 1; }
    return $bad
}


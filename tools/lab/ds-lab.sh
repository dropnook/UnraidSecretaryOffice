#!/bin/bash
# tools/lab/ds-lab.sh — what Ms. Moverelli, Unraid's mover and Jack Streamer do to a share's datasets between two backup runs,
# for real on Tower (brief fix-1996/brief-moverelli-lab.md). Runs ON Tower as root, beside jack-lab.sh and real-lab.sh
# (their functions are sourced: real-lab's Kopia, engine, run_one() and its invariant; jack-lab's tools).
#
#   bash ds-lab.sh run <version> <story|all>      bash ds-lab.sh stories | table
#
# Shares (Unraid's own «Add Share», comment uso-lab): lyes (yes: cache -> array, include disk2 = a ZFS array disk), lpref
# (prefer: array disk2 -> cache), ljack (yes, include disk1 = XFS; Jack's). Their datasets cache/<s> and disk2/<s> are made
# anew per story (lab datasets only, by name). Ms. Moverelli's run, Unraid's mover (its script, CFGPATH = one share) and
# Jack's live fetch/--release are the real ones of each version (jack-lab.sh). Evidence: /mnt/cache/lab/out/<version>/ds-<story>/.
set -u
MJ=/mnt/cache/lab/mj
source <(sed '/^case \${1:-} in/,$d' "$MJ/jack-lab.sh")
LAB=/mnt/cache/lab
POOLS=(cache disk1 disk2)          # the bases truth_take() and k_manifest() look at (no pool function of real-lab is called)
DS_STORIES=(yes-gone yes-kept prefer-gone prefer-kept mover-gone joint-gone)
RUNS_AFTER=0

ds_guard() {
    local s
    [[ $(id -u) == 0 && $(hostname) == Tower ]] || die "Tower, root only"
    for s in lyes lpref ljack; do
        tr -d '\r' < /boot/config/shares/$s.cfg 2>/dev/null | grep -qx 'shareComment="uso-lab"' || die "share $s is not the lab's"
    done
}
ds_fresh() {     # ds_fresh <share> <base>...: the share's datasets destroyed (lab shares only) and made anew, empty, as shfs makes them
    local s=$1 b; shift
    [[ $s == lyes || $s == lpref || $s == ljack ]] || die "ds_fresh refused: $s"
    for b in cache disk2; do
        zfs list -H -o name "$b/$s" >/dev/null 2>&1 && { zfs destroy -r "$b/$s" || die "zfs destroy -r $b/$s"; }
        [[ -d /mnt/$b/$s ]] && rmdir "/mnt/$b/$s" 2>/dev/null
    done
    if [[ -d /mnt/disk1/$s ]]; then OUT=${OUT:-$MJ/out}; local e; for e in /mnt/disk1/"$s"/* /mnt/disk1/"$s"/.[!.]*; do [[ -e $e ]] && rm -rf --one-file-system -- "$e"; done; rmdir "/mnt/disk1/$s"; fi
    for b in "$@"; do
        if [[ $b == disk1 ]]; then mkdir -p "/mnt/disk1/$s"; else zfs create "$b/$s" || die "zfs create $b/$s"; fi
        chown nobody:users "/mnt/$b/$s"; chmod 777 "/mnt/$b/$s"
    done
}
guids() { local b; for b in cache disk2; do printf '%s=%s ' "$b/$1" "$(zfs get -H -o value guid "$b/$1" 2>/dev/null || echo -)"; done; echo; }
note_ds() { say "  datasets: $(guids "$1")snapshots: $(zfs list -H -t snapshot -o name -r "cache/$1" "disk2/$1" 2>/dev/null | wc -l)"; echo "$(date +%T) $1 $(guids "$1")" >> "$OUT/guids"; }
put() {          # put <dir> <name> <n>: n files of random bytes
    local i; mkdir -p "$1"
    for (( i = 1; i <= $3; i++ )); do head -c $(( (i * 7919 % 300 + 1) * 1024 )) /dev/urandom > "$1/$2-$i.bin"; done
    chown -R nobody:users "$1"
}
ds_engine() {    # ds_engine <share> <retention>: Kopia repository and the engine's setup for this share alone
    SHARES=("$1"); SHARES0=("$1"); STORY_NOW=ds-$ST; ENG=$TREE
    DATA=$MJ/data/$V-ds-$ST/ub; rm -rf --one-file-system "$DATA"; mkdir -m 700 -p "$DATA"
    eval "dec_ds_${ST//-/_}() { jq -n --arg s '$1' --arg r '$2' '{(\"share|\" + \$s + \"|retention\"): \$r}'; }"
    notify_stub; shares_cfg; cp /boot/config/shares/"$1".cfg "$LAB/shares-cfg/"
    k_container; repo_new "ds-lab/$V/$ST-$(date +%Y%m%d-%H%M%S)/"; echo "ds-lab/$V/$ST" > "$OUT/repo"
    eng setup.sh --plan > "$OUT/setup-plan.out" 2>&1 || die "setup --plan failed"
    decisions "$DATA/state/setup-plan.json" > "$OUT/decisions.json"
    eng setup.sh --apply="$OUT/decisions.json" > "$OUT/setup-apply.out" 2>&1
    [[ $(jq -r .result "$DATA/state/setup-status.json") == ok ]] || die "setup --apply: $(jq -r .result "$DATA/state/setup-status.json")"
    cp "$DATA/settings.ini" "$OUT/"
    ENG_READY=1
}
run() {          # run <label>: real-lab's run_one (the invariant: LOSS, SILENT, SNAP) plus the holds named
    run_one "$1"
    local d; d=$(ls -d "$OUT"/run"$RUN_N"-* | head -1)
    jq -r '.warning_items[]? | select(.code | test("^part_|deleted|share_")) | "\(.code) \(.params | tostring)"' "$d/status.json" 2>/dev/null > "$d/holds"
    if [[ -s $d/holds ]]; then say "  HOLD: $(tr '\n' ';' < "$d/holds")"; echo "HOLD run$RUN_N-$1: $(tr '\n' ';' < "$d/holds")" >> "$OUT/holds"; fi
    jq -e '.held? // [] | length > 0' "$d/parts-held.json" >/dev/null 2>&1 && say "  parts-held: $(jq -c '[.held[] | {key, why}]' "$d/parts-held.json")"
    note_ds "${SHARES[0]}"
}
md_for() {       # Ms. Moverelli's lab folders for one share (jack-lab's moverelli_setup, her shares folder = that share)
    moverelli_setup; rm -f "$MD/shares/"*.cfg; cp /boot/config/shares/"$1".cfg "$MD/shares/"
    mkdir -p "$MJ/moverc"; rm -f "$MJ/moverc/"*.cfg; cp /boot/config/shares/"$1".cfg "$MJ/moverc/"
}
write_new() { put "/mnt/user/$1/new-$RUN_N" new 3; sync; say "event: 3 files written through /mnt/user/$1"; note_ds "$1"; truth_take; }

# ------------------------------------------------------------------------------------------------ the stories
ds_yes() {       # ds_yes <retention> <tool: moverelli|mover>
    ds_fresh lyes cache disk2
    put /mnt/cache/lyes/a pool 6; put /mnt/disk2/lyes/b disk 4
    jack_setup; md_for lyes; mover_bin; rm -f "$MJ/moverc/"*.cfg; cp /boot/config/shares/lyes.cfg "$MJ/moverc/"
    ds_engine lyes "$1"; truth_take; note_ds lyes
    run before; for s in lyes; do cp "$OUT/run1-before/k-$s" "$OUT/pre-$s"; done
    if [[ $2 == mover ]]; then mover_run 1; else moverelli_run 1; fi; note_ds lyes
    run after-move
    write_new lyes
    run after-write; run after-write-2
    if [[ $2 == mover ]]; then mover_run 2; else moverelli_run 2; fi; note_ds lyes
    run after-move-2; run after-move-2b
}
ds_prefer() {    # ds_prefer <retention>
    ds_fresh lpref disk2
    put /mnt/disk2/lpref/a disk 8
    jack_setup; md_for lpref
    ds_engine lpref "$1"; truth_take; note_ds lpref
    run before; cp "$OUT/run1-before/k-lpref" "$OUT/pre-lpref"
    moverelli_run 1; note_ds lpref
    run after-move
    write_new lpref
    run after-write; run after-write-2
}
ds_joint() {     # Jack Streamer's fetch and give-back with her run between, on a share the backup covers (retention 0 0 0)
    ds_fresh ljack cache disk1
    fixture; rm -f "$OUT/truth"            # jack-lab's fixture (its own truth file goes; real-lab's truth per share below)
    jack_setup; md_for ljack
    ds_engine ljack "0 0 0"; truth_take; note_ds ljack
    run before; cp "$OUT/run1-before/k-ljack" "$OUT/pre-ljack"
    jack_fetch_bg a; jack_wait a; note_ds ljack
    run after-fetch
    jack_release a; moverelli_run 1; note_ds ljack                # his give-back, then her part (the joint run's order)
    run after-giveback
    jack_fetch_bg b; jack_wait b; note_ds ljack                   # his fetch: the share's root on the pool made anew
    run after-fetch-2; run after-fetch-2b
}
st_yes_gone()    { ds_yes "0 0 0" moverelli; }
st_yes_kept()    { ds_yes "2 0 0" moverelli; }
st_prefer_gone() { ds_prefer "0 0 0"; }
st_prefer_kept() { ds_prefer "2 0 0"; }
st_mover_gone()  { ds_yes "0 0 0" mover; }
st_joint_gone()  { ds_joint; }

ds_story() {
    V=$1; ST=$2; TREE=$MJ/tree/$V; ENG=$TREE
    [[ -f $TREE/backup/backup.sh ]] || die "no tree $TREE"
    OUT=$LAB/out/$V/ds-$ST; [[ -e $OUT ]] && mv "$OUT" "$OUT.before-$(date +%H%M%S)"
    mkdir -p "$OUT"; : > "$OUT/red"; : > "$OUT/judged"; : > "$OUT/notes"; RUN_N=0
    say "=== $V / ds-$ST"
    "st_${ST//-/_}"
    local line
    if [[ -s $OUT/red ]]; then line="red	$(sort -u "$OUT/red" | head -4 | tr '\n' ';')"
    elif [[ -s $OUT/holds ]]; then line="held	$(wc -l < "$OUT/holds") runs: $(head -2 "$OUT/holds" | tr '\n' ';')"
    else line="green	$(tail -1 "$OUT/judged")"; fi
    printf 'ds-%s\t%s\t%s\n' "$ST" "$V" "$line" | tee "$OUT/verdict" >&2
    [[ $ENG_READY == 1 ]] && { eng backup.sh --unmount > "$OUT/unmount.out" 2>&1; ENG_READY=0; }
    return 0
}

case ${1:-} in
    run) ds_guard; mkdir -p "$LAB/out"
        if [[ $3 == all ]]; then for st in "${DS_STORIES[@]}"; do ds_story "$2" "$st"; done; else ds_story "$2" "$3"; fi ;;
    table) cat "$LAB"/out/*/ds-*/verdict 2>/dev/null ;;
    stories) printf '%s\n' "${DS_STORIES[@]}" ;;
    *) sed -n '2,6p' "$0"; exit 2 ;;
esac

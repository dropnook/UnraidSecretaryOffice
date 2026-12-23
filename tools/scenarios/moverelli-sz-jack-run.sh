#!/bin/bash
# Wish 24 (2.0.3) beside Jack Streamer (JK-HIRED-LIST): media with two ages, both 0 days — everything is due at
# once — and *.srt always on the pool. Her «Run now» and the joint run leave every film of his list on the pool, his list
# as he wrote it; our own large file in media goes to the array, our .srt stays; a copy of his under its temporary name
# (.uso-jack-copy-…) stays untouched; nothing of his comes back a second time (no to and fro). Pre-release (~5 min).
. "$(dirname "$0")/lib.sh"
scenario_begin moverelli-sz-jack-run
needs tower docker
cell() { local n=$1 ok=$2; shift 2; _row cell "$n" "$( ((ok)) && echo green || echo red)" "$*"; say "cell $n: $( ((ok)) && echo ok || echo RED) — $*"; }
fresh_beat() { local t; t=$(_sc_now); ask moverelli.refresh '{}' 60 >/dev/null
    wait_for 45 "a heartbeat after the files were written" bash -c "(( \$(stat -c %Y $RUN/agent.json) >= $t ))"; }
F=media/uso-wip-m-sz3 T=.uso-jack-copy-0123456789abcdef
state JK-HIRED-LIST
list=$(_st_jack_list)
put_files SZ3 cache $F 1 --age 40d --name ours.bin && put_files SZ3 cache $F 1 --age 40d --name ours.srt && put_files SZ3 cache $F 1 --age 40d --name $T \
    || _row state put_files red "the files could not be written"
undo_push files_unput SZ3
undo_push bash -c 'rm -rf /mnt/*/media/uso-wip-m-sz3'
fresh_beat
mv_settings_note SZ3 || _row state settings red "her settings could not be read"
undo_push mv_settings_back SZ3
set=$(jq -c '.global.keep_ext = ["srt"] | .shares.media = ((.shares.media // {skip: false, min_age: null, move_when_used_above: null, files: [], patterns: []})
    + {min_age: null, age_by_size: true, size_limit: 100000000, min_age_small: 0, min_age_large: 0})' "$KEEP_STASH/SZ3/moverelli.settings")
touch "$KEEP/.mv-touched"
mv_settings_save "$set" || _row state MV-SETUP red "her save was refused: $(ask_last '.error')"
# films the joint run's fetch brings onto the pool: back to their disk (as moverelli-jk-hired-list-run)
media_back() { local rel b f; [[ -f $KEEP/before/inventory/media.tsv ]] || return 0
    while IFS= read -r f; do rel=${f#/mnt/cache/media/}
        grep -qxF -- "$f" "$KEEP/media-cache-before.txt" && continue
        b=$(awk -F'\t' -v r="$rel" '$1 == r && $5 != "cache" {print $5; exit}' "$KEEP/before/inventory/media.tsv")
        [[ -n $b ]] && mkdir -p "/mnt/$b/media/$(dirname "$rel")" && mv -- "$f" "/mnt/$b/media/$rel" && say "undo: $rel back to $b"
    done < <(find /mnt/cache/media -type f ! -path '*uso-wip-m-sz3*' 2>/dev/null)
    local i d; for i in 1 2 3 4 5; do       # (a parent empties only once its children are gone: again, deepest first)
        find /mnt/cache/media -mindepth 1 -depth -type d -empty 2>/dev/null | while IFS= read -r d; do
            grep -qxF -- "$d" "$KEEP/media-dirs-before.txt" || rmdir -- "$d" 2>/dev/null; done; done; }
undo_push media_back
track_share media
fresh_beat
find /mnt/cache/media -type f 2>/dev/null | sort >"$KEEP/media-cache-before.txt"
find /mnt/cache/media -type d 2>/dev/null | sort >"$KEEP/media-dirs-before.txt"
snap_before
look() { # <cell prefix>
    local n=0 all=0 f; while IFS= read -r f; do all=$((all + 1)); [[ -f $f ]] && n=$((n + 1)); done < <(grep '^/mnt/cache/media/' "$list" 2>/dev/null)
    ((all > 0 && n == all)) && cell "$1-his-films" 1 "all $n films of his list on the pool" || cell "$1-his-films" 0 "$n of $all films of his list on the pool"
    [[ -f /mnt/cache/$F/ours.srt && -f /mnt/cache/$F/$T && ! -e /mnt/cache/$F/ours.bin && -n $(ls /mnt/disk*/$F/ours.bin 2>/dev/null) && -z $(ls -A /mnt/disk*/$F/ours.srt /mnt/disk*/$F/$T 2>/dev/null) ]] \
        && cell "$1-ours" 1 "ours.bin on the array; ours.srt and his copy under its temporary name on the pool" || cell "$1-ours" 0 "$(ls -A /mnt/cache/$F /mnt/disk*/$F 2>/dev/null | paste -sd' ' -)"
}
flow MV-RUN
look run
flow MV-RUN-SCHED
look joint
# to and fro: a film she moved to the array in one run and he fetched back in the same
tf=$(jq -r '[.picture.files[]? | select(.name | test("uso-wip-m-sz3") | not)] | (map(select(.who == "her") | .name)) - ((map(select(.who == "her") | .name)) - (map(select(.who == "jack" and .to == "cache") | .name))) | join(" ")' "$D/moverelli/night.json" 2>/dev/null)
[[ -z $tf ]] && cell no-to-and-fro 1 "no film moved by her and fetched back by him" || cell no-to-and-fro 0 "moved by her and fetched back: $tf"
allow INV-COUNTS "the joint run's fetch is Jack Streamer's, not hers — her count is her own part"
check standard
scenario_end

#!/bin/bash
# Wish 24 (2.0.3): «never» below and above her limit X, for real. uso-yes: small files (below 100 MB) after 30 days, large ones
# never. First without a limit: six large files of 40 days stay, the small one of 40 days goes. Then with a limit just at
# what the pool uses (1.2 to 4.4 GB too much): now the large ones go too, the oldest first, only until the pool is below X — the file «*.keep» of 40 days
# never, though it is the oldest; the reason says «room». Only this share has a limit meanwhile. Pre-release (~4 min).
. "$(dirname "$0")/lib.sh"
scenario_begin moverelli-sz-never-limit-run
needs tower zfs
cell() { local n=$1 ok=$2; shift 2; _row cell "$n" "$( ((ok)) && echo green || echo red)" "$*"; say "cell $n: $( ((ok)) && echo ok || echo RED) — $*"; }
fresh_beat() { local t; t=$(_sc_now); ask moverelli.refresh '{}' 60 >/dev/null
    wait_for 45 "a heartbeat after the files were written" bash -c "(( \$(stat -c %Y $RUN/agent.json) >= $t ))"; }
F=uso-yes/uso-wip-m-sz2
# base.sh's asides in the share's root would go before anything with «never», and the inventories leave them out (as
# moverelli-dk-pool-full-run-sched): out of the share meanwhile
aside_off() { local b; for b in $(bases); do [[ -d /mnt/$b/uso-yes/.uso-base-aside ]] || continue
    mkdir -p "$KEEP_STASH/SZ2-ASIDE/$b" && mv "/mnt/$b/uso-yes/.uso-base-aside" "$KEEP_STASH/SZ2-ASIDE/$b/" || return 1; done; }
aside_back() { local d b; for d in "$KEEP_STASH"/SZ2-ASIDE/*/; do [[ -d $d ]] || continue; b=$(basename "$d")
    [[ -d /mnt/$b/uso-yes ]] || install -d -o nobody -g users -m 0777 "/mnt/$b/uso-yes"
    mv "$d.uso-base-aside" "/mnt/$b/uso-yes/" && rmdir "$d" || return 1; done; rmdir "$KEEP_STASH/SZ2-ASIDE" 2>/dev/null; return 0; }
undo_push aside_back
aside_off || _row state aside red "base.sh's asides could not be set apart"
_st_mv_configured || _row state moverelli red "Ms. Moverelli isn't set up (the base)"
put_files SZ2 cache $F 1 --size 200M --age 60d --name big.keep && put_files SZ2 cache $F 1 --age 40d --name small.bin \
    && put_files SZ2 cache $F/a 3 --size 1G --age 50d --name old.bin && put_files SZ2 cache $F/b 3 --size 1G --age 40d --name young.bin \
    || _row state put_files red "the files could not be written"
undo_push files_unput SZ2
undo_push bash -c 'rm -rf /mnt/*/uso-yes/uso-wip-m-sz2'
fresh_beat
mv_settings_note SZ2 || _row state settings red "her settings could not be read"
undo_push mv_settings_back SZ2
rule() { jq -c --argjson x "$1" '.global.move_when_used_above = 0 | .shares = (.shares | map_values(.move_when_used_above = null)) | .global.keep_ext = ["keep"]
    | .shares["uso-yes"] = {skip: false, min_age: null, move_when_used_above: $x, files: [], patterns: [],
        age_by_size: true, size_limit: 100000000, min_age_small: 30, min_age_large: "never"}' "$KEEP_STASH/SZ2/moverelli.settings"; }
touch "$KEEP/.mv-touched"
mv_settings_save "$(rule 0)" || _row state MV-SETUP red "her save was refused: $(ask_last '.error')"
track_share uso-yes
fresh_beat
on() { find /mnt/cache/$F -type f -printf '%f\n' 2>/dev/null | sort | paste -sd' ' -; }
pct() { local u a; read -r u a < <(zfs list -Hp -o used,avail cache); echo $(( (u * 100 + u + a - 1) / (u + a) )); }
# the highest limit the pool is over by at least 1.2 GB (her target: below it, a whole percent)
limit() { local u a; read -r u a < <(zfs list -Hp -o used,avail cache); echo $(( (u - 1200000000) * 100 / (u + a) + 1 )); }
big='big.keep old-0001.bin old-0002.bin old-0003.bin young-0001.bin young-0002.bin young-0003.bin'
flow MV-RUN
[[ $(on) == "$big" ]] && cell never-below 1 "without a limit only small.bin went; stayed: $big" || cell never-below 0 "on the pool: «$(on)»"
x=$(limit)
mv_settings_save "$(rule "$x")" || _row state MV-LIMIT red "her save with X $x was refused: $(ask_last '.error')"
snap_before
flow MV-RUN
now=$(pct) left=$(on)
say "X $x %, the pool now $now %, on the pool: $left"
((now < x)) && cell below-x 1 "the pool is below X again ($now % < $x %)" || cell below-x 0 "the pool at $now %, X $x %"
[[ $left == 'big.keep'* ]] && cell keep-stays 1 "big.keep, the oldest, stayed on the pool" || cell keep-stays 0 "big.keep left the pool: «$left»"
# the older ones first: none of «young» gone while one of «old» is there
[[ $left != "$big" ]] && ! { [[ $left == *old-* ]] && (($(grep -o 'young-' <<<"$left" | wc -l) < 3)); } && cell oldest-first 1 "the older large ones went first" || cell oldest-first 0 "on the pool: «$left»"
[[ $left == *young-* ]] && cell only-to-x 1 "not more than X asked for: the rest stayed" || cell only-to-x 0 "every large file went"
why=$(jq -r --arg f "$F/" '[.recent[]? | select(.name | startswith($f)) | .why // "none"] | unique | join(" ")' "$D/moverelli/status.json" 2>/dev/null)
[[ $why == room ]] && cell why 1 "the reason: room" || cell why 0 "her status says «$why»"
check standard
scenario_end

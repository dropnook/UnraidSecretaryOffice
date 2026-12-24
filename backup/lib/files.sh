# shellcheck shell=bash
##############################################################################
# 15. The unencrypted USB disk: its copies (2.93)
##############################################################################
# Sourced at the end of lib/common.sh. backup.sh calls target_files_phase <id> (its phase loop), files_stop (its cleanup, before
# the disk is let go) and target_forget (--target-forget). The ground - the disk, its marker, its mount - is section 14 of
# common.sh; nothing there knows this file.
#
# WHAT LIES ON THE DISK (plain XFS with reflinks, mounted with UB_TGT_MOUNT_OPTS)
#   LIESMICH - README.txt        how to bring everything back by hand, German and English
#   .uso-target.json             the marker (the office's)
#   .uso-reserve                 16 MB for the day the disk is full: XFS then refuses even the rename a delete begins with (_fl_reserve)
#   <folder>/                    this server's folder (targets.ini and the marker name it)
#     .uso-ended.json            the runs that ended cleanly, by the server that made them (files_ended_note): only for what is said of a state
#     Shares/<share>/  Apps/<app>/  VMs/<vm>/  Flash/        a UNIT: what is copied and goes back as one
#       <YYYY-MM-DD_HHMM>/       a STATE: complete, the unit as it was that night - every dated folder is one
#       .uso/<YYYY-MM-DD_HHMM>.json   its record; a dated folder without a valid one counts for nothing and is never touched
#       .uso/neu, .uso/neu.json  the copy being made and how far it is
#       .uso/weg-...             being deleted: renamed first, so that a half-deleted folder never looks like a state
#       .uso/weg-teil            the file rsync is writing (its --temp-dir): renamed into .uso/neu once it is whole
# HOW A STATE IS MADE (2.99.6). A share, an app, the flash: a reflink clone of the state before, and every file that changed is
# written anew as a whole beside it and renamed into its place. An unchanged file lies on the disk once, whichever states have it; a
# changed one shares no block with its older versions. A VM: no clone - every state is a full copy of its own, also of a VM that did not
# change (files_vm_full). Up to 2.99.5 the changed blocks of a file were written into its clone: every night scattered them further
# over the disk (a VM's disk on a full USB disk: hours), and one bad sector hit every state that had the block. The states made that way stay
# readable and run out with the retention. No state shares an inode with any other, so nothing can change an older one - and NO
# WRITER EVER GETS A DATED PATH: cp writes into .uso/neu, rsync into .uso/neu and .uso/weg-teil, rm into .uso/weg-... (a test greps this file for it).
#
# WHEN A STATE EXISTS: the filesystem synced without an error -> the disk and its marker still there -> its record written,
# fsynced, renamed, fsynced -> .uso/neu renamed to the date -> fsynced. A `sync -f` reports a write the kernel lost exactly
# ONCE: never tried again, a failed one means no checkpoint, no commit and the end of the step.
#
# A COPY CUT OFF (power, the disk pulled, a stop, the array) goes on in the next run: the files it finished stay, the one it was
# writing begins again from its start.
#   * A half file never has its name: rsync writes it in .uso/weg-teil and renames it when it is whole. What a cut leaves there goes with
#     the next run's first deletes. It is not gone on with: whether a half file still fits the one on the server (a VM that ran since) shows only once both
#     sides are read to the end, and then the copy would be patched again - what this way of copying is there to avoid.
#     The price: a single file that takes longer than the time between two stops never gets done; it starts over each time
#   * A finished file counts only when it is proven. The disk may keep the rename and lose the file's last blocks. .uso/neu.json holds the last
#     checkpoint (the time a sync that went well BEGAN); every file touched since gets a time no file has (UB_FILES_ODD), then each of
#     those is read and compared with the server's (files_verify): the same - it gets its time back and stays; anything else - it keeps
#     the mark, and rsync writes it anew as a whole. A copy with such a mark left never becomes a state
#   * Every hardlink in .uso/neu is broken first: they are those of its first try, not tonight's. (A VM's: copied again)
# When the SESSION that wrote it did not end cleanly (below), its checkpoints count for nothing: everything ever written into it is
# compared. What was only cloned was not written: its blocks are the older state's.
#
# A SESSION THAT DID NOT END CLEANLY leaves the states committed in it, and the copy it was making, in doubt: a USB bridge may
# have confirmed a flush it never did. state/target-<id>/session.json on the SERVER says which run that was; the next copy compares the content of
# what those states wrote. disk.json can't say it: it speaks of the disk's last moment, whoever used it.
#
# NOTHING HERE WAITS FOR EVER, AND THE ENGINE'S OWN SHELL NEVER TOUCHES THE DISK: a call into a filesystem whose disk stalls
# can't be ended. Short questions run through files_do (a limit), whatever writes or syncs through files_write (waited for while the
# disk MOVES, ub_left_wait), long things through files_job (a wait loop that looks at the array, the disk, the room, the clock,
# the checkpoints and whether anything moves). What runs on the disk's side is a function _fl_*, always in a child, and one
# that can't be ended is remembered (target_left): with one alive nothing says «may be unplugged» (target_storage_close). A child cut off from its engine (killed) stops at its next step (_fl_alive).
#
# ON THE SERVER, state/target-<id>/: writer (the writers' lock, files_lock), session.json (above), states.json (what is on the disk - the pages read it, the disk lies
# in a drawer), confirm.json (the office writes it: «that loss is right», unit -> seq), told.json (when a loss was last said, and since when the disk is low),
# forget.json (target_forget), noroom.json (the units that did not fit: what they needed, what was free, when they were last tried).
# state/meant-empty.json: the user's «That's intended…», state/disks-seen.json: which disks and pools were ever mounted here (files_meant, files_seen_look).

UB_FILES_ODD="1971-03-05 07:11:13.271828183 UTC"           # a time no file has (with «1970», files dated 1970 stayed wrong)
UB_FILES_ODD_BEFORE="1971-03-05 07:11:13.271828182 UTC"
UB_FILES_CHECKPOINT="${UB_FILES_CHECKPOINT:-300}"          # a checkpoint every so many seconds
UB_FILES_WAIT="${UB_FILES_WAIT:-3}"                        # after a clone: keeps its own ctimes out of the touch-back (2 s)
UB_FILES_DO="${UB_FILES_DO:-120}"                          # a short thing on the disk may take so long (s)
UB_FILES_READ="${UB_FILES_READ:-1800}"                     # reading all its records and folders (writing out: UB_TGT_STILL)
UB_FILES_STALL="${UB_FILES_STALL:-1800}"                   # nothing read, written or computed for so long: ended
UB_FILES_ROOM="${UB_FILES_ROOM:-2147483648}"               # less free while a copy runs: ended - never to the last block
UB_FILES_CLONE=2048                                        # what the clone of a state is reckoned to take for each of its files (its inode, its name, its folder; measured 2026-12-24: 640 to 790 bytes)
UB_FILES_TRIES="${UB_FILES_TRIES:-3}"                      # an unfinished copy with an older state: so many runs, then anew
UB_FILES_MISSED="${UB_FILES_MISSED:-100}"                  # more names not read than this: the copy failed
UB_FILES_LOST="${UB_FILES_LOST:-104857600}"                # less than this gone is no suspicious loss, however little there was before (bytes)
UB_FILES_TELL="${UB_FILES_TELL:-604800}"                   # a suspicious loss nobody answered: said again after so long
UB_FILES_RETRY="${UB_FILES_RETRY:-604800}"                 # a unit that did not fit is tried again after so long, whatever the numbers say (s)
UB_FILES_LOCK="${UB_FILES_LOCK:-30}"                       # a writer an earlier run left behind is given so long to end (s)
UB_FILES_BIG="${UB_FILES_BIG:-1073741824}"                 # a file of a share from this size on that changes time after time is named (files_big)
UB_FILES_BIG_MAX=50                                        # so many of them at most, the largest
UB_FILES_STATE_RE='^[0-9]{4}-[0-9]{2}-[0-9]{2}_[0-9]{4}$'
UB_FILES_README="LIESMICH - README.txt"
UB_FILES_RESERVE=".uso-reserve"; UB_FILES_RESERVE_SIZE=16777216
UB_FILES_ENDED=".uso-ended.json"; UB_FILES_ENDED_MAX=1000   # in the server's folder: the runs that ended cleanly (files_ended_note)

FL_ID=""; FL_MP=""; FL_ROOT=""; FL_TMP=""                  # the target, its mount, its folder there, our files in RAM
FL_GIVE=""                                                 # why the rest of the step isn't tried: full | yanked | sync | stuck | changed
FL_PID=""; FL_WHY=""; FL_CP_PID=""; FL_CP_T0=0             # the long command going on, why it was ended; the checkpoint going on
FL_PHASE=""; FL_CHECK=0; FL_COPY=0; FL_NEU=""              # the copy going on (copy = a checkpoint may be written), .uso/neu
FL_T_NOW=0; FL_T_MONO=0                                    # the two clocks at the last look
FL_SIZE=0; FL_AVAIL=0
FL_SERVER=""; FL_IDS='[]'                                  # this server's id; the ids whose states are ours (heir_of too)
declare -ga FL_LAYERS=() FL_RS=()                          # rsync's sources of the unit, the first wins; its arguments
FL_CONFIRM='{}'; FL_UNCLEAN='[]'; FL_NORECORD=false; FL_SESSION=""   # confirm.json; session.json (files_session_read); 1: ours is open
FL_DISK=""; FL_DISK_WAS=""; FL_DISK_OLD=""; FL_TOKEN=""                # which disk this is (files_session_read): its id, same|new|legacy|clone, a clone's old id, the marker's token
FL_DISK_WHY=""; FL_OPENS=0                                 # a clone's token: copy|set_back|unknown; how often this disk was opened
FL_TAKEN=""                                                # taken over here since our notes (review M2)
FL_TRUSTED='[]'                                            # of FL_UNCLEAN: the runs whose clean end is noted on the disk beside their states (UB_FILES_ENDED) - compared all the same, never called «in doubt» (review K4, rounds 4 and 5)
FL_DISK_NEW=""                                             # 1: the notes have no entry for this disk yet, its marker doesn't carry FL_DISK and the token
FL_CP_NEW=0; FL_CP_MOVES=""; FL_CP_AT=0                    # the time of the checkpoint going on; what the disk had done, and when that last changed
FL_KEPT=""                                                 # the first unit something old of which could not be deleted
FL_FORGET=""; FL_DOING=""; FL_UNSURE=""                    # 1: target_forget, no run; the short thing going on; 1: a sync was ended, nobody heard its answer
declare -gA FL_MEANT=()                                    # «That's intended…»: empty:<folder>, base:<disk or pool> (files_meant_read)
declare -gA FL_SEEN=()                                     # disks and pools that were mounted on this server once -> their filesystems' ids (files_seen_look)
declare -gA FL_BEGUN=()                                    # unit without any state -> its unfinished first copy of this run, as states.json has a unit
declare -gA FL_SAID=()                                     # unit -> what became of it in this run (states.json)
# The unit at work: kind, name, its name in the status (<share>, app:<n>, vm:<n>, flash), its folder (Shares/<n> ...) and path on the disk
FU_KIND=""; FU_NAME=""; FU_KEY=""; FU_DIR=""; FU_PATH=""; FU_PLACE=false; FU_U='{}'; FU_N=""; FU_NJ=null
FU_HELD=""; FU_HELD_V=""; FU_HELD_T=""; FU_HELD_SAID=""; FU_FAIL=""; FU_FAIL_V=""; FU_FAIL_T=""; FU_RULE=""      # _SAID: the run has said it already
FU_BASE=""; FU_SEQ=1; FU_STARTED=0; FU_TRIES=1; FU_COMPARE=""; FU_DOUBT=""; FU_STATE=""; FU_PRINT=""; FU_PKG=""; FU_BASES=""; FU_SOURCE_T=0
FU_FILES=0; FU_BYTES=0; FU_BYTES_FROM=0; FU_MISSED='[]'; FU_VANISHED=0; FU_SUSPECT=null
FU_MEANT=""                                                # 1: a folder of it is empty tonight and meant to be
FU_RULES_SUM=""; FU_CLAMP_KEPT='[]'; FU_CLAMP_NEW='[]'; FU_CLAMP_N=0; FU_CLAMP_B=0   # files_clamped_keep, files_clamped_find
declare -ga FU_HIDDEN=()                                   # folders behind a file of the same name on an earlier disk or pool: not copied (files_hidden)
FU_LEFT=""; FU_LEFT_T=""; FO=""                            # an app or VM the user left out altogether: its (first) folder, why; files_out's answer
FU_BIG='[]'; FU_ROOM=null                                  # files_big; a VM's state: what it takes on the disk
FU_NEED=""                                                 # a unit that did not fit: the bytes it needs at most
FL_UNITS=0                                                 # how many units tonight that may need room (not those held before they begin, files_order_held)
declare -ga FU_PARTS=() FU_EMPTY=() FU_LIVE=() FU_SHARES=() FU_OFF=(); FU_OFF_AT=0     # FU_OFF: folders of a VM read live while it is off, since when

# --- The disk's side: short things --------------------------------------------------------------------------------------
files_mono() { local up _; read -r up _ </proc/uptime; printf '%s' "${up%.*}"; }
# files_do <seconds> <command ...> -> its exit code, its output in $FL_TMP/do: a question, so long and no longer. One that doesn't
# end: the step is over - the disk doesn't answer, and whatever is asked next would only wait as well
files_do() {
    local lim="$1"
    shift
    files_short "$1" ub_left_run "$lim" "$@"
}
# files_write <command ...> - the same for whatever writes or syncs: a slow disk with much in the server's memory is waited for as long as
# it gets on with it; given up after UB_TGT_STILL seconds without a move, or at the array stop (the run ends then)
files_write() { files_short "$1" ub_left_wait "${TGT_DISK[$FL_ID|dev]##*/}" "$@"; }
files_short() { # <its name> <runner> <the runner's argument> <command ...>
    local rc how="$2" arg="$3"
    FL_DOING="$1"
    shift 3
    [[ "$FL_GIVE" != "stuck" ]] || return 125
    : >"$FL_TMP/do"
    "$how" "$arg" "$FL_TMP/do" "$@"; rc=$?
    target_left "$rc"
    if (( rc == 124 || rc == 125 )); then
        [[ "$how" != "ub_left_wait" ]] || FL_UNSURE=1
        array_stop_check "writing to the USB disk"
        FL_GIVE="stuck"
        log_file "  ($1 ${2:-} did not end - the disk does not answer)"
    elif (( rc != 0 )) && [[ -s "$FL_TMP/do" ]]; then
        log_file "  ($1: $(head -c 400 "$FL_TMP/do" | tr '\n' ' '))"
    fi
    return "$rc"
}
# _fl_alive - (in a child) the engine that started it is still there: $$ is its pid in every subshell
_fl_alive() { [[ -d "/proc/$$" ]]; }
# _fl_put <file in RAM> <file on the disk> - written beside, fsynced, renamed over, its folder fsynced
_fl_put() {
    rm -f -- "$2.tmp" && cat -- "$1" >"$2.tmp" && sync -- "$2.tmp" && _fl_alive && mv -fT -- "$2.tmp" "$2" && sync -- "${2%/*}"
}
# _fl_dir <folder ...> - each a real folder, made when it isn't there, its entry fsynced
_fl_dir() {
    local d
    for d in "$@"; do
        [[ ! -L "$d" ]] || return 1
        if [[ ! -d "$d" ]]; then mkdir -m 0755 -- "$d" && sync -- "${d%/*}" || return 1; fi
    done
}
_fl_free() { stat -f -c '%S %b %a' -- "$1" >"$2" && { _fl_reserve_is "$1/$UB_FILES_RESERVE" && echo reserve || echo none; } >>"$2"; }
# files_free -> FL_SIZE, FL_AVAIL (bytes); 1: not to be had. The reserve is never free: what it takes is taken off as long as it isn't there
files_free() {
    local bs tot av has
    files_do 60 _fl_free "$FL_MP" "$FL_TMP/free" || return 1
    { read -r bs tot av; read -r has; } <"$FL_TMP/free"
    is_uint "$bs" && is_uint "$tot" && is_uint "$av" || return 1
    FL_SIZE=$(( bs * tot )); FL_AVAIL=$(( bs * av ))
    [[ "$has" == "reserve" ]] || FL_AVAIL=$(( FL_AVAIL > UB_FILES_RESERVE_SIZE ? FL_AVAIL - UB_FILES_RESERVE_SIZE : 0 ))
    TGT_FREE_GB=$(( FL_AVAIL / 1073741824 ))
    return 0
}
# files_gone - the disk is gone: asked until it is there again or stayed away for UB_TGT_GONE_CONFIRM seconds
files_gone() {
    target_disk_gone "$FL_ID" || return 1
    target_gone_begin
    while target_disk_gone "$FL_ID"; do
        if target_gone_look "$FL_ID"; then FL_GIVE="yanked"; TGT_DISK[$FL_ID|yanked]=1; return 0; fi
        sleep 1 8>&- 9>&-
    done
    return 1
}
# files_there - before every clone, copy, rename and delete: still this partition, its options in force, the marker unchanged, its folder a
# real one. Each read has its own limit in there; asked here and not in a child, so that what it leaves behind is remembered
files_there() {
    local t0=$SECONDS
    [[ -z "$FL_GIVE" ]] || return 1
    FL_DOING="target_storage_there"
    while ! target_storage_there "$FL_ID"; do
        if target_left_any; then FL_GIVE="stuck"; return 1; fi
        files_gone && return 1
        # udev takes a disk's link away for a moment when it reads the disk anew: the disk is still there, asked once more
        if target_usb_dev "$FL_ID" >/dev/null || (( SECONDS - t0 > UB_TGT_GONE_CONFIRM )); then FL_GIVE="changed"; return 1; fi
        sleep 1 8>&- 9>&-
    done
    return 0
}

# --- The disk's side: long things ---------------------------------------------------------------------------------------
files_tree() { local c; for c in $(pgrep -P "$1" 2>/dev/null); do files_tree "$c"; done; printf '%s\n' "$1"; }
files_over() { local st; st="$(_ub_proc_state "$1")"; [[ -z "$st" || "$st" == Z ]]; }
# files_end <pid> [seconds] - the process and what it started ended: TERM, after <seconds> KILL. 1: still there (it waits in
# the kernel on the disk) - never waited for
files_end() {
    local pid="$1" lim="${2:-10}" pids p t0=$SECONDS killed="" left
    [[ -n "$pid" ]] || return 0
    pids="$(files_tree "$pid")"
    # shellcheck disable=SC2086  # a list of pids
    kill -TERM $pids 2>/dev/null
    while :; do
        left=""
        for p in $pids; do files_over "$p" || left+=" $p"; done
        [[ -n "$left" ]] || break
        if [[ -z "$killed" ]] && (( SECONDS - t0 >= lim )); then
            killed=1
            pids="$(for p in $pids; do files_over "$p" || files_tree "$p"; done | LC_ALL=C sort -u)"
            # shellcheck disable=SC2086
            kill -KILL $pids 2>/dev/null
        elif [[ -n "$killed" ]] && (( SECONDS - t0 >= lim + 5 )); then
            for p in $left; do UB_LEFT_PID="$p"; target_left 125; done
            disown "$pid" 2>/dev/null
            return 1
        fi
        sleep 0.2 8>&- 9>&-
    done
    wait "$pid" 2>/dev/null
    return 0
}
# TWO WRITERS NEVER WORK IN THE SAME .uso/neu: whoever writes to the disk holds the lock state/target-<id>/writer (fd 7, flock). Unlike
# the engine's lock and the target's (fd 9 and 8, closed for every child) it is INHERITED on purpose by everything the step
# starts - so it stays held as long as any of them lives, also after the engine itself was killed. A run that finds it held ends
# those processes first (they can only be an earlier run's: this one has the engine's lock), says so, and begins only with the
# lock in its hand; one that can't be ended (it waits in the kernel): nothing goes to the disk in this run.
files_lock_file() { printf '%s/target-%s/writer' "$UB_STATE" "$1"; }
# files_writers <id> -> the pids that hold the lock's file open on fd 7, this engine's own shell not among them
files_writers() {
    local f d p
    f="$(readlink -f -- "$(files_lock_file "$1")" 2>/dev/null)"
    [[ -n "$f" ]] || return 0
    for d in /proc/[0-9]*/fd/7; do
        p="${d#/proc/}"; p="${p%%/*}"
        [[ "$p" != "$$" && "$p" != "$BASHPID" && "$(readlink "$d" 2>/dev/null)" == "$f" ]] && printf '%s\n' "$p"
    done
    return 0
}
# files_lock <id> - 0: the lock is ours. 1: a writer of an earlier run could not be ended
files_lock() {
    local id="$1" f p pids t0=$SECONDS said=""
    f="$(files_lock_file "$id")"
    mkdir -p -m 0700 "${f%/*}" 2>/dev/null
    [[ ! -L "$f" ]] && { : >>"$f"; } 2>/dev/null && exec 7>>"$f" || return 1
    while ! flock -n 7; do
        pids=""
        for p in $(files_writers "$id" 7>&-); do files_over "$p" || pids+=" $p"; done
        if [[ -z "$said" ]]; then
            said=1
            log "  Target '${TGT[$id|name]:-$id}': a copy of an earlier run is still writing to its disk (its run was ended by force; process${pids:- unknown}) - ended first, what it copied is kept and compared"
        fi
        if (( SECONDS - t0 >= UB_FILES_LOCK )); then exec 7>&-; return 1; fi
        # shellcheck disable=SC2086  # a list of pids
        if [[ -n "$pids" ]]; then if (( SECONDS - t0 >= 10 )); then kill -KILL $pids 2>/dev/null; else kill -TERM $pids 2>/dev/null; fi; fi
        sleep 1 7>&- 8>&- 9>&-
    done
    return 0
}
files_unlock() { { exec 7>&-; } 2>/dev/null; return 0; }

# What the running command did so far: bytes read and written and the processor's time of it and its children
files_moved() {
    local p
    for p in $(files_tree "$1"); do
        awk '$1 == "rchar:" || $1 == "wchar:" { print $2 }' "/proc/$p/io" 2>/dev/null
        sed 's/^.*) //' "/proc/$p/stat" 2>/dev/null | awk '{ print $12 + $13 }'
    done | awk '{ s += $1 } END { printf "%d", s }'
}
# files_neu_json <file> [clean] - the record of the copy going on, as it is now
files_neu_json() {
    jq -nc --arg phase "$FL_PHASE" --arg base "$FU_BASE" --arg run "$TS" --arg server "$FL_SERVER" --arg clean "${2:-}" --argjson seq "$FU_SEQ" \
        --argjson started "$FU_STARTED" --argjson copy "$FL_COPY" --argjson check "$FL_CHECK" --argjson tries "$FU_TRIES" --arg name "$FU_NAME" \
        '{v: 1, name: $name, phase: $phase, base: (if $base == "" then null else $base end), run: $run, seq: $seq, started: $started, copy_from: $copy,
          checkpoint: $check, clean: ($clean == "clean"), tries: $tries, server_id: $server}' >"$1"
}
_fl_checkpoint() { sync -f -- "$2" && _fl_alive && _fl_put "$1" "$3"; }     # <record in RAM> <neu> <neu.json>
# files_cp_start - a checkpoint in the background: the time it begins counts, written only after a sync that went well
files_cp_start() {
    local keep="$FL_CHECK"
    FL_CP_T0="$(files_mono)"; FL_CP_NEW="$(date +%s)"; FL_CP_AT="$FL_CP_T0"; FL_CP_MOVES=""
    FL_CHECK="$FL_CP_NEW"; files_neu_json "$FL_TMP/cp.json"; FL_CHECK="$keep"
    _fl_checkpoint "$FL_TMP/cp.json" "$FL_NEU" "$FL_NEU.json" >"$FL_TMP/cp.out" 2>&1 </dev/null 8>&- 9>&- &
    FL_CP_PID=$!
}
# files_cp_look - 0: nothing wrong (none running, still running, went well); 1: it failed, or didn't end (FL_WHY)
files_cp_look() {
    [[ -n "$FL_CP_PID" ]] || return 0
    if files_over "$FL_CP_PID"; then
        if wait "$FL_CP_PID" 2>/dev/null; then FL_CHECK="$FL_CP_NEW"; FL_CP_PID=""; return 0; fi
        FL_CP_PID=""
        log_file "  (a checkpoint failed: $(head -c 400 "$FL_TMP/cp.out" | tr '\n' ' '))"
        FL_WHY="sync"; return 1
    fi
    local now; now="$(files_mono)"
    ub_moves_read "${TGT_DISK[$FL_ID|dev]##*/}"
    [[ "$UB_MOVES" == "$FL_CP_MOVES" ]] || { FL_CP_MOVES="$UB_MOVES"; FL_CP_AT="$now"; }
    (( now - FL_CP_AT < UB_TGT_STILL && now - FL_CP_T0 < UB_TGT_WRITE_MAX )) && return 0
    FL_WHY="stuck"; return 1
}
files_cp_wait() { # the checkpoint going on waited for (never ended: a sync's error is said once, to whoever asked)
    while [[ -n "$FL_CP_PID" ]]; do
        array_stop_check "writing to the USB disk"
        files_cp_look || return 1
        [[ -n "$FL_CP_PID" ]] && sleep 0.5 8>&- 9>&-
    done
    return 0
}
# files_clock - a wall clock set back while files are written: they would look older than the checkpoint and never be
# compared after a cut. Both times go down to where the clock stood, at once
files_clock() {
    local now mono low
    now="$(date +%s)"; mono="$(files_mono)"
    if (( now - FL_T_NOW < mono - FL_T_MONO - 1 )); then
        low=$(( now - (mono - FL_T_MONO) - 1 ))
        if [[ "$FL_PHASE" == "copy" ]] && (( low < FL_CHECK || low < FL_COPY )); then
            files_cp_wait || return 1
            if (( low < FL_CHECK )); then FL_CHECK="$low"; fi
            if (( low < FL_COPY )); then FL_COPY="$low"; fi
            log "  (the server's clock was set back - the copy's checkpoint goes back with it)"
            files_neu_json "$FL_TMP/clock.json"
            files_write _fl_put "$FL_TMP/clock.json" "$FL_NEU.json" || { FL_WHY="${FL_GIVE:-sync}"; return 1; }
        fi
    fi
    FL_T_NOW="$now"; FL_T_MONO="$mono"
    return 0
}
# files_job <what it is> <command ...> - a long command on the disk, waited for in steps of UB_ARRAY_LOOK seconds. Its output in
# $FL_TMP/out, its errors in $FL_TMP/err. Its exit code; 125 when it was ended here - FL_WHY (and FL_GIVE): yanked, full, stuck, sync.
# While FL_PHASE is "copy" it also looks at the room and makes the checkpoints; while it is "clone" at the room alone (2.99.12: a tree of
# long names and links takes more than UB_FILES_CLONE for each file - cut off, the unfinished clone goes, the states stay)
files_job() {
    local what="$1" w got rc=0 moved=-1 m m_at m_look=0 cp_at
    shift
    FL_WHY=""
    [[ -z "$FL_GIVE" ]] || { FL_WHY="$FL_GIVE"; return 125; }
    array_stop_check "$what"
    : >"$FL_TMP/out"; : >"$FL_TMP/err"
    FL_T_NOW="$(date +%s)"; FL_T_MONO="$(files_mono)"; m_at="$FL_T_MONO"; cp_at="$FL_T_MONO"
    target_gone_begin
    "$@" >"$FL_TMP/out" 2>"$FL_TMP/err" </dev/null 8>&- 9>&- &
    FL_PID=$!
    while :; do
        array_stop_check "$what"
        sleep "${UB_ARRAY_LOOK:-5}" 8>&- 9>&- &
        w=$!; got=""
        wait -n -p got "$FL_PID" "$w"; rc=$?
        [[ "$got" == "$FL_PID" ]] && break
        if [[ "$got" != "$w" ]]; then                    # neither (a bash without wait -p): the sleep's time
            wait "$w" 2>/dev/null
            kill -0 "$FL_PID" 2>/dev/null || { wait "$FL_PID"; rc=$?; break; }
        fi
        files_clock || break
        if target_gone_look "$FL_ID"; then FL_WHY="yanked"; break; fi
        if (( $(files_mono) - m_look >= (UB_FILES_STALL < 60 ? 1 : 30) )); then
            m_look="$(files_mono)"; m="$(files_moved "$FL_PID")"
            if [[ "$m" != "$moved" ]]; then moved="$m"; m_at="$m_look"; fi
            if (( m_look - m_at >= UB_FILES_STALL )); then FL_WHY="stuck"; break; fi
        fi
        if [[ "$FL_PHASE" == "copy" || "$FL_PHASE" == "clone" ]]; then
            if files_free; then (( FL_AVAIL >= UB_FILES_ROOM )) || { FL_WHY="full"; break; }
            elif [[ -n "$FL_GIVE" ]]; then FL_WHY="$FL_GIVE"; break; fi
            [[ "$FL_PHASE" == "copy" ]] || continue
            files_cp_look || break
            if [[ -z "$FL_CP_PID" ]] && (( $(files_mono) - cp_at >= UB_FILES_CHECKPOINT )); then cp_at="$(files_mono)"; files_cp_start; fi
        fi
    done
    kill "$w" 2>/dev/null; wait "$w" 2>/dev/null
    if [[ -n "$FL_WHY" ]]; then
        files_end "$FL_PID" "$([[ "$FL_WHY" == "yanked" ]] && echo 3 || echo 10)" || FL_WHY="stuck"
        rc=125
    fi
    FL_PID=""
    if [[ "$FL_WHY" != "stuck" ]] && ! files_cp_wait; then rc=125; fi
    # given up: the checkpoint is ended as well - left running it would hold the disk, and nobody would know of it
    if [[ -n "$FL_CP_PID" ]]; then files_end "$FL_CP_PID" 1; FL_CP_PID=""; FL_UNSURE=1; fi
    (( rc == 0 )) || array_stop_check "$what"
    if (( rc != 0 )) && files_gone; then FL_WHY="yanked"; rc=125; fi
    case "$FL_WHY" in yanked) TGT_DISK[$FL_ID|yanked]=1; FL_GIVE="yanked" ;; ?*) FL_GIVE="$FL_WHY" ;; esac
    return "$rc"
}
# files_sync - the disk's filesystem, once, with a limit. Anything but 0 ends the step: the error is never said a second time
files_sync() {
    [[ -z "$FL_GIVE" ]] || return 1
    files_write sync -f -- "$FL_MP" && return 0
    [[ -n "$FL_GIVE" ]] || files_gone || FL_GIVE="sync"
    return 1
}
files_array_stop() { [[ "${ARRAY_STOP:-no}" == "yes" ]] || array_stopping; }
# files_stop - the run ends inside the step (backup.sh cleanup, before the disk is let go): the writers ended, and with a copy
# going on one last sync and a clean checkpoint (the array stop waits 20 s for it, a stop by hand as long as the disk moves) -
# the next run goes on from here without comparing anything twice
files_stop() {
    local ok=1 rc t0=$SECONDS
    [[ -n "$FL_ID" ]] || return 0
    # something short was going on when the stop came: ended first - it may be a commit or a delete, and two never write side by side
    ub_left_abort; rc=$?; target_left "$rc"
    if (( rc != 0 )); then
        case "$FL_DOING" in ""|_fl_free|_fl_scan|_fl_facts|_fl_weg_free|_fl_lost|_fl_name|target_storage_there) ;; *) ok=""; FL_UNSURE=1 ;; esac      # only a question: nothing lost
        (( rc != 125 )) || { ok=""; FL_GIVE="stuck"; }
    fi
    if [[ -n "$FL_PID" ]]; then
        log "Ending the copy to the disk of '${TGT[$FL_ID|name]:-$FL_ID}' ..."
        files_end "$FL_PID" 8 || ok=""
        FL_PID=""
    fi
    # its sync may hear of a lost write, and that is said once: waited for while the disk moves; at the array stop 8 s, a disk gone: not at all
    while [[ -n "$FL_CP_PID" ]]; do
        if ! files_cp_look; then ok=""; FL_GIVE="${FL_GIVE:-$FL_WHY}"; break; fi
        [[ -n "$FL_CP_PID" ]] || break
        if target_disk_gone "$FL_ID" || { (( SECONDS - t0 >= 8 )) && files_array_stop; }; then ok=""; break; fi
        sleep 0.5 8>&- 9>&-
    done
    if [[ -n "$FL_CP_PID" ]]; then ok=""; FL_UNSURE=1; files_end "$FL_CP_PID" 1 || FL_GIVE="stuck"; FL_CP_PID=""; fi
    if [[ -n "$ok" && "$FL_PHASE" == "copy" && -z "$FL_GIVE" && -d "$FL_TMP" ]] && ! target_disk_gone "$FL_ID"; then
        FL_CHECK="$(date +%s)"; files_neu_json "$FL_TMP/cp.json" clean
        if files_array_stop; then files_do 20 _fl_checkpoint "$FL_TMP/cp.json" "$FL_NEU" "$FL_NEU.json"; rc=$?
        else files_write _fl_checkpoint "$FL_TMP/cp.json" "$FL_NEU" "$FL_NEU.json"; rc=$?; fi
        if (( rc == 0 )); then log "  what arrived is kept - the next run goes on there"
        else
            log "  no last checkpoint - the next run goes on from the one before"
            if (( rc == 124 || rc == 125 )); then FL_UNSURE=1; else FL_GIVE="${FL_GIVE:-sync}"; fi
        fi
    fi
    FL_PHASE=""
    [[ -z "$FL_FORGET" && -d "$FL_TMP" ]] && files_states_write
    files_let_go
    files_clean_up
    return 0
}
files_clean_up() { [[ "$FL_TMP" == /tmp/uso-files.* && -d "$FL_TMP" ]] && rm -rf -- "$FL_TMP"; FL_TMP=""; FL_ID=""; return 0; }

# --- What stays off the disk: Kopia's ignore rules as rsync's -----------------------------------------------------------
# The same rules as in Kopia mode - the global ones AND the unit's own AND the engine's, all together (Kopia itself takes the
# source's own list OR the inherited one) -, relative to the share whatever it lies on: on this disk nothing is «split».
# Kopia 0.23.1's reading (compared with its binary and, in the suite, with a port of its matcher):
#   * «name», «name/» at any depth; a slash inside or in front: from the top; «**/x», «/**/x» at any depth, the top too;
#     a trailing slash: folders only; «#recycle» is a name like any other, braces too
#   * a «**» that is no whole part of the path is one «*» - but at the very start («**x/y») it goes over folders
#   * a «*» with text behind it can also end in the NEXT folder, at its first letter: «/a*foo» leaves out abc/foo too
#   * «?» is one letter, not one byte; rsync's is a byte - so one per length in UTF-8
# What can't be said for certain (a «!…», a backslash, «//», a class that is more than letters) is not guessed: files_rule
# returns 1, the unit is held and the rule named - never more on an open disk than the user allowed. With two or more such
# «*» in one part every combination is left out: at worst a look-alike stays off the disk, never less.
# files_rule <rule> -> FR: rsync's patterns. Nothing in it for a rule that fits nothing («/»)
files_rule() {
    local LC_ALL=C r="$1" dir="" top="" x p
    local -a parts=() alts=( "" ) more=() one=()
    FR=()
    [[ -n "$r" && "$r" != "/" ]] || return 0
    [[ "$r" != '!'* && "$r" != *\\* && "$r" != *//* && "$r" != *[[:cntrl:]]* ]] || return 1
    while [[ "$r" == *'***'* ]]; do r="${r//'***'/'**'}"; done
    [[ "$r" == */ ]] && { dir="/"; r="${r%/}"; }
    if [[ "$r" == /* ]]; then top="/"; r="${r#/}"; [[ "$r" == '**/'* ]] && top=""
    elif [[ "$r" == '**'[!/]* ]]; then r="${r:1}"          # at the very start it goes over folders: the rest at any depth
    elif [[ "$r" == */* && "$r" != '**/'* ]]; then top="/"; fi
    while [[ "$r" == '**/'* ]]; do r="${r#'**/'}"; top=""; done
    if [[ "$r" == '**' ]]; then FR=( "*$dir" ); return 0; fi
    IFS=/ read -r -a parts <<<"$r"
    local i n=${#parts[@]}
    for (( i = 0; i < n; i++ )); do
        p="${parts[i]}"; more=()
        if [[ "$p" == '**' ]]; then
            # in the middle: any number of folders, also none; at the end: everything below
            for x in "${alts[@]}"; do (( i == n - 1 )) || more+=( "$x" ); more+=( "$x${x:+/}**" ); done
        else
            files_rule_part "$p" "$([[ -z "$top" && $i -eq 0 ]] && echo any)" || return 1
            for x in "${alts[@]}"; do for p in "${FRP[@]}"; do more+=( "$x${x:+/}$p" ); done; done
        fi
        alts=( "${more[@]}" )
        (( ${#alts[@]} <= 256 )) || return 1
    done
    for x in "${alts[@]}"; do [[ -n "$x" ]] && FR+=( "$top$x$dir" ); done
    return 0
}
# files_rule_part <one part of a rule> [any] -> FRP: how rsync says it ("a/b" where a «*» ends in the next folder).
# any: the first part of a rule for any depth - a «*» at its start needs no second reading there
files_rule_part() {
    local LC_ALL=C s="$1" any="${2:-}" c seen="" x y
    local -a out=( "" ) nx=()
    local one2=$'[\xc2-\xdf]' one3=$'[\xe0-\xef]' one4=$'[\xf0-\xf4]' tail=$'[\x80-\xbf]'
    while [[ -n "$s" ]]; do
        nx=()
        if [[ "$s" == '*'* ]]; then
            while [[ "$s" == '*'* ]]; do s="${s:1}"; done
            for x in "${out[@]}"; do
                nx+=( "$x*" )
                [[ -z "$s" || ( -n "$any" && -z "$seen" ) ]] || nx+=( "$x?*/" )
            done
        elif [[ "$s" == '?'* ]]; then
            s="${s:1}"
            for x in "${out[@]}"; do nx+=( "$x"$'[\x01-.0-\x7f]' "$x$one2$tail" "$x$one3$tail$tail" "$x$one4$tail$tail$tail" ); done
        elif [[ "$s" =~ ^\[([A-Za-z0-9](-[A-Za-z0-9])?|[ _.,=@+~#%])+-?\] ]]; then
            y="${BASH_REMATCH[0]}"; s="${s:${#y}}"
            for x in "${out[@]}"; do nx+=( "$x$y" ); done
        else
            c="${s:0:1}"; s="${s:1}"
            [[ "$c" != '[' ]] || return 1
            for x in "${out[@]}"; do nx+=( "$x$c" ); done
        fi
        seen=1; out=( "${nx[@]}" )
        (( ${#out[@]} <= 256 )) || return 1
    done
    FRP=( "${out[@]}" )
    return 0
}
# files_lit <path> -> the path itself as a pattern: in one without wildcards rsync takes a backslash as it is
files_lit() {
    local p="$1"
    if [[ "$p" == *[*?[]* ]]; then p="${p//\\/\\\\}"; p="${p//\*/\\*}"; p="${p//\?/\\?}"; p="${p//\[/\\[}"; fi
    printf '%s' "$p"
}
# files_rules_user <file> <kind> <name> <rule ...> - the user's rules into the file (NUL after each, rsync's merge file: «- pattern» -
# an --exclude would read «- », «+ » and «!» at a pattern's start as something else). A rule that begins with one of the
# share's pools or disks (written while the share was «split» in Kopia) also counts without it. 1: FU_RULE can't be said
files_rules_user() {
    local f="$1" kind="$2" name="$3" r b sh x seg rest
    shift 3
    for r in "$@"; do
        [[ -n "$r" ]] || continue
        local -a all=( "$r" )
        if rule_anchored "$r" && [[ "$r" != '!'* ]]; then
            x="${r#/}"; sh="$name"; b=""
            if [[ "$kind" != "share" ]]; then sh="${x%%/*}"; b="/$sh"; x="${x#*/}"; fi
            seg="${x%%/*}"; rest=""; [[ "$x" == */?* ]] && rest="${x#*/}"
            if [[ -n "$rest" && "$kind" != "flash" ]]; then
                while IFS= read -r x; do
                    [[ -n "$x" ]] || continue
                    # shellcheck disable=SC2053   # a pattern on purpose, but only where the share is put together per base tonight
                    if [[ "$x" == "$seg" ]] || [[ "${SHARE_MOUNTED[$sh]:-}" == "split" && "$x" == $seg ]]; then in_list "$b/$rest" "${all[@]}" || all+=( "$b/$rest" ); fi
                done < <(share_bases "$sh")
            fi
        fi
        for x in "${all[@]}"; do
            files_rule "$x" || { FU_RULE="$r"; return 1; }
            (( ${#FR[@]} == 0 )) || printf -- '- %s\0' "${FR[@]}" >>"$f"
        done
    done
    return 0
}
# files_rules <kind> <name> -> $FL_TMP/rules, everything that stays off the disk for the unit; 1: FU_RULE
files_rules() {
    local kind="$1" n="$2" f="$FL_TMP/rules" t in nf sh rel x b
    local -a own=()
    : >"$f"; FU_RULE=""
    # (2.94) what never goes to Kopia (lib/common.sh KOPIA_NEVER: a copy of Jack Streamer's under its temporary name, maybe cut short) never goes
    # here either - exactly those two names, at any depth, first in the list. Other than in Kopia they hold in a unit with rules of its own too
    for x in "${KOPIA_NEVER[@]}"; do printf -- '- %s\0' "$x" >>"$f"; done
    files_rules_user "$f" "$kind" "$n" "${KOPIA_IGNORE[@]}" || return 1
    if [[ "$kind" == "flash" ]]; then
        files_rules_user "$f" flash "" "${FLASH_KOPIA_IGNORE[@]}" || return 1
        for x in "${FLASH_NEVER[@]}"; do printf -- '- /%s\0' "$(files_lit "$x")" >>"$f"; done
        return 0
    fi
    mapfile -t own < <(cfg_list "$kind|$n|kopia_ignore")
    files_rules_user "$f" "$kind" "$n" "${own[@]}" || return 1
    [[ "$kind" == "share" ]] || return 0
    # new folders nobody decided on, folders of apps and VMs kept local: the engine wrote these rules itself, a name with every
    # character Kopia takes for a pattern as «?» - each of those is one byte
    while IFS= read -r x; do
        [[ -n "$x" ]] || continue
        x="${x#/}"
        if [[ "${SHARE_MOUNTED[$n]:-}" == "split" ]]; then x="${x#*/}"; fi
        printf -- '- /%s\0' "$x" >>"$f"
    done <<<"${NEW_RULES[$n]:-}"$'\n'"${KEPT_RULES[$n]:-}"
    # the place's working data, and (2.94) the found packages of another server (found-<day>/): never on a USB disk
    while IFS= read -r x; do [[ -n "$x" ]] && printf -- '- %s\0' "$x" >>"$f"; done < <(kopia_place_rules "$n"; place_found_rules "$n")
    # the folders of apps and VMs with a unit of their own - never their packages: the place holds them all
    while IFS='|' read -r t in nf; do
        [[ -n "$t" ]] || continue
        while IFS='|' read -r sh rel; do
            [[ "$sh" == "$n" && -n "$rel" ]] && printf -- '- /%s/\0' "$(files_lit "$rel")" >>"$f"
        done < <(kopia_item_parts "$t" "$in" -)
    done < <(kopia_items)
    [[ "$n" != "${DUMPS_SHARE:-}" ]] || files_rules_packages "$f"
    return 0
}
# files_rules_packages <file> - what the user leaves out of an app's or a VM's own unit stays out of its package in the place
# too. Not followed on paper: rsync lists the package with those rules and without, the difference is left out by name. A rule
# that can't be translated: the package stays out as a whole, said (its unit is held and named as well)
files_rules_packages() {
    local f="$1" t n nf pf rel x y k mp b top
    local -a own=() srcs=() inc=()
    local -A had=()
    k=0
    while IFS= read -r mp; do
        [[ -n "$mp" ]] || continue
        ro_bind "$mp" "$UB_STAGE/files/p$k/$DUMPS_SHARE" && srcs+=( "$UB_STAGE/files/p$k/" )
        k=$((k+1))
    done < <(share_mount_points "$DUMPS_SHARE")
    mkdir -p "$FL_TMP/empty"
    while IFS='|' read -r t n nf; do
        [[ -n "$t" ]] || continue
        mapfile -t own < <(cfg_list "$t|$n|kopia_ignore")
        for x in "${KOPIA_IGNORE[@]}"; do rule_anchored "$x" && own+=( "$x" ); done       # read from the unit's top, not the place's
        (( ${#own[@]} )) || continue
        pf="$(item_pkg "$t" "$n")"; [[ "$pf" == "-" ]] && pf="$(pkg_folder "$n")"
        rel="$(dumps_rel)/${t}s/$pf"
        : >"$FL_TMP/prules"; : >"$FL_TMP/p0"; : >"$FL_TMP/p1"
        if (( ${#srcs[@]} != k )) || ! files_rules_user "$FL_TMP/prules" "$t" "$n" "${own[@]}"; then
            printf -- '- /%s/\0' "$(files_lit "$rel")" >>"$f"
            log "  the package of $t '$n' stays out of the backup place's copy: what its rules leave out of it can't be said for certain"
            continue
        fi
        inc=(); b=""
        while IFS= read -r x; do b+="/$x"; inc+=( "--filter=+ $(files_lit "$b")/" ); done <<<"${DUMPS_SHARE}"$'\n'"${rel//\//$'\n'}"
        inc+=( "--filter=+ $(files_lit "$b")/**" '--filter=- *' )
        LC_ALL=C timeout 300 rsync -rlDn '--out-format=%n' "${inc[@]}" "${srcs[@]}" "$FL_TMP/empty/" >"$FL_TMP/p0" 2>/dev/null; x=$?
        LC_ALL=C timeout 300 rsync -rlDn '--out-format=%n' --from0 "--filter=. $FL_TMP/prules" "${inc[@]}" "${srcs[@]}" "$FL_TMP/empty/" >"$FL_TMP/p1" 2>/dev/null; y=$?
        if (( x != 0 || y != 0 )); then
            printf -- '- /%s/\0' "$(files_lit "$rel")" >>"$f"
            log "  the package of $t '$n' stays out of the backup place's copy: it could not be listed"
            continue
        fi
        had=()
        while IFS= read -r x; do had[$x]=1; done <"$FL_TMP/p1"
        top=""
        while IFS= read -r x; do
            [[ "$x" == "$DUMPS_SHARE/$rel/"* && -z "${had[$x]:-}" ]] || continue
            [[ -n "$top" && "$x" == "$top"* ]] && continue
            top=""; [[ "$x" == */ ]] && top="$x"
            files_unesc "$x"
            printf -- '- /%s\0' "$(files_lit "${FE#"$DUMPS_SHARE"/}")" >>"$f"
        done < <(LC_ALL=C sort "$FL_TMP/p0")
    done < <(kopia_items)
    files_unbind
    return 0
}
# files_unbind - the private staging area empty again; 1: something is still mounted there
files_unbind() { [[ -z "$(mounts_below "$UB_STAGE/files")" ]] || umount_tree "$UB_STAGE/files"; [[ -z "$(mounts_below "$UB_STAGE/files")" ]]; }
# files_unesc <name as rsync prints it> -> FE: the name («\#012» is a byte in octal)
files_unesc() {
    local LC_ALL=C s="$1" pre c
    FE=""
    while [[ "$s" == *'\#'[0-7][0-7][0-7]* ]]; do
        pre="${s%%'\#'[0-7][0-7][0-7]*}"
        s="${s:${#pre}}"
        printf -v c "\\${s:2:3}"
        FE+="$pre$c"; s="${s:5}"
    done
    FE+="$s"
}

# --- The states on the disk: read, judged, kept, deleted ----------------------------------------------------------------
# _fl_scan <server's folder> <output in RAM> [<unit>] -> <output>.list (lines «kind<TAB>unit<TAB>name») and <output>.json (one line per
# record: {f: its path, j: what is in it or null}). Names come from the folders, never from a record; only real folders and plain
# files of at most 1 MiB, on the disk's own device. U a unit, D a dated folder, J a record, W something half deleted, N a copy
# being made, X what nobody here made (a link, a unit on another device, a name with a line break - its name isn't said then)
_fl_scan() {
    local R="$1" out="$2" only="${3:-}" LC_ALL=C k u n f b dev
    local -a units=() js=()
    shopt -s nullglob dotglob
    : >"$out.list"; : >"$out.json"
    [[ -d "$R" && ! -L "$R" ]] || return 0
    dev="$(stat -c %d -- "$R")" || return 1
    for k in Shares Apps VMs Flash; do
        [[ -e "$R/$k" || -L "$R/$k" ]] || continue
        if [[ -L "$R/$k" || ! -d "$R/$k" ]]; then printf 'X\t%s\t\n' "$k" >>"$out.list"; continue; fi
        if [[ "$k" == "Flash" ]]; then units=( "$R/Flash" ); else units=( "$R/$k"/* ); fi
        for u in "${units[@]}"; do
            n="${u#"$R"/}"
            [[ -z "$only" || "$n" == "$only" ]] || continue
            if [[ "$n" == *[[:cntrl:]]* ]] || { [[ "$n" == *[!\ -~]* ]] && ! printf '%s' "$n" | iconv -f UTF-8 -t UTF-8 >/dev/null 2>&1; }; then
                printf 'X\t%s\t\n' "$k" >>"$out.list"; continue
            fi
            if [[ -L "$u" || ! -d "$u" ]] || [[ "$(stat -c %d -- "$u")" != "$dev" ]]; then printf 'X\t%s\t%s\n' "$k" "$n" >>"$out.list"; continue; fi
            printf 'U\t%s\t\n' "$n" >>"$out.list"
            for f in "$u"/[0-9]*; do
                b="${f##*/}"
                [[ "$b" =~ $UB_FILES_STATE_RE ]] || continue
                if [[ -d "$f" && ! -L "$f" ]]; then printf 'D\t%s\t%s\n' "$n" "$b" >>"$out.list"; else printf 'X\t%s\t%s\n' "$n" "$b" >>"$out.list"; fi
            done
            if [[ -L "$u/.uso" || ( -e "$u/.uso" && ! -d "$u/.uso" ) ]]; then printf 'X\t%s\t.uso\n' "$n" >>"$out.list"; continue; fi
            [[ -d "$u/.uso" ]] || continue
            for f in "$u/.uso"/*; do
                b="${f##*/}"
                case "$b" in
                    neu)    if [[ -d "$f" && ! -L "$f" ]]; then printf 'N\t%s\tneu\n' "$n" >>"$out.list"; else printf 'X\t%s\tneu\n' "$n" >>"$out.list"; fi ;;
                    weg-*)  [[ "$b" =~ ^weg-[0-9a-z_.-]+$ && -d "$f" && ! -L "$f" ]] && printf 'W\t%s\t%s\n' "$n" "$b" >>"$out.list" ;;
                    *.json) [[ "${b%.json}" == "neu" || "${b%.json}" =~ $UB_FILES_STATE_RE ]] || continue
                            [[ -f "$f" && ! -L "$f" ]] && (( $(stat -c %s -- "$f") <= 1048576 )) || continue
                            js+=( "$f" ); printf 'J\t%s\t%s\n' "$n" "${b%.json}" >>"$out.list" ;;
                esac
            done
        done
    done
    (( ${#js[@]} )) || return 0
    printf '%s\0' "${js[@]}" | xargs -0r -n 500 jq -ncR 'reduce inputs as $l ({}; .[input_filename] = ((.[input_filename] // "") + $l + "\n"))
        | to_entries[] | {f: .key, j: (.value | try fromjson catch null)}' >>"$out.json" || return 1       # a record not read is no state without one
}
# files_judge - the one place that says what a state is worth, what stays and what goes: a plain calculation on what _fl_scan
# read (tested on its own). Order is the running number (seq), never the name: a night with a wrong clock must not stay «newest».
#   usable     a dated folder with a valid record of ours (server_id among $ids)
#   suspicious its record says so and nobody confirmed it (seq above confirm.json's and the states' own «confirmed»). Older than
#              the first such state: FROZEN, never deleted. From there on two groups with the retention each for itself: up to
#              the last such state, and from it on - a source that comes and goes can't fill the disk. The first and the last
#              such state stay as well: only they say that something is frozen (thinned out, they took the good states with them)
#   doubt      the run that made it did not end cleanly (session.json)
#   drop       what the retention lets go: the newest state of each of the last d days, w weeks, m months THAT HAVE STATES
#              stays. Of a VM (2.99.6) the newest n full copies; its states of the old kind (full not true) run out as the days, weeks and
#              months would have it with the states made since, also those that are gone already - counted by themselves they would
#              stay for ever beside two full copies. Never the newest; and while that one is in doubt (or of this very run: the session isn't over), never the
#              one before it that isn't. A VM's full copy of this very run is the exception (2.99.6): it was committed after a `sync -f` that went
#              well, and what the user set is the number of copies he means to have - so the copies beyond it go right after it, not in the
#              next run (between runs exactly keep_vms, while one is written one more)
# shellcheck disable=SC2016   # jq's
UB_FILES_JUDGE='
def whole: type == "number" and . >= 0 and . < 1e15 and . == floor;
def plain: if type == "object" then map_values(if whole then floor else . end) else . end;      # «5.0» and «1e3» are 5 and 1000 to all who read them here
def clean_name: type == "string" and length > 0 and length < 5000 and (test("[\u0000-\u001f\u007f]") | not);
def rel: clean_name and (startswith("/") | not) and (split("/") | all(. != "" and . != "." and . != ".."));
def stname: type == "string" and test("^[0-9]{4}-[0-9]{2}-[0-9]{2}_[0-9]{4}$");
def week: try (.[0:10] | strptime("%Y-%m-%d") | mktime | strftime("%G-%V")) catch "";
def kind_of: {Shares: "share", Apps: "app", VMs: "vm", Flash: "flash"}[split("/")[0]];
def lists($k): (.[$k] | type == "array" and length <= 100000 and all(.[]; rel));
def good($dir; $st):
    type == "object" and .v == 1 and .complete == true and .state == $st and ($st | week) != ""
    and (.seq | whole) and .seq >= 1 and .seq < 1e12 and (.run | clean_name)
    and (.unit | type == "object" and .kind == ($dir | kind_of) and (.name | clean_name))
    and (.server_id | type == "string" and test("^[0-9a-f]{16}$"))
    and (.started | whole) and (.copy_from | whole) and (.finished | whole) and (.files | whole) and (.bytes | whole)
    and lists("parts") and lists("empty") and lists("live") and (.bases | type == "array" and all(.[]; clean_name))
    and (.missed | type == "array" and length <= 10000 and all(.[]; type == "object" and (.path | rel) and (.from == null or (.from | stname))))
    and (.suspect == null or (.suspect | type == "object")) and (.confirmed == null or (.confirmed | whole));
def keep($d; $w; $m):
    reduce .[] as $s ({d: [], w: [], m: [], k: []};
        ($s.state[0:10]) as $day | ($s.state | week) as $wk | ($s.state[0:7]) as $mon
        | (((.d | index([$day])) == null) and (.d | length) < $d) as $a
        | (((.w | index([$wk])) == null) and (.w | length) < $w) as $b
        | (((.m | index([$mon])) == null) and (.m | length) < $m) as $c
        | if $a then .d += [$day] else . end | if $b then .w += [$wk] else . end | if $c then .m += [$mon] else . end
        | if $a or $b or $c then .k += [$s.state] else . end) | .k;
def day_s: .[0:10] | strptime("%Y-%m-%d") | mktime;
def month_n: (.[0:4] | tonumber) * 12 + (.[5:7] | tonumber);
def keep_vm($d; $w; $m; $n):
    . as $g | map(select(.full == true)) as $new | map(select(.full != true)) as $old
    | ($new[0:$n] | map(.state))
      + (if ($old | length) == 0 then [] else
            ($g[0].seq - $old[0].seq) as $made | (($g[0].state | day_s) - ($old[0].state | day_s)) as $s | (($g[0].state | month_n) - ($old[0].state | month_n)) as $mon
            | def left($all; $gone): $all - ([$made, ([$gone, 0] | max)] | min) | if . < 0 then 0 else . end;
            $old | keep(left($d; $s / 86400 | floor); left($w; $s / 604800 | floor); left($m; $mon)) end);
($list | split("\n") | map(select(length > 0) | split("\t"))) as $l
| ($js | map({key: .f, value: (.j | plain)}) | from_entries) as $j
| ($l | map(select(.[0] == "U") | .[1])) as $dirs
| [$dirs[] as $dir
   | ($l | map(select(.[1] == $dir))) as $u
   | ($u | map(select(.[0] == "D") | .[2])) as $dated
   | ($u | map(select(.[0] == "W") | .[2])) as $weg
   | (($u | map(select(.[0] == "N")) | length) > 0) as $neu
   | (reduce ($u[] | select(.[0] == "J") | .[2]) as $n ({}; .[$n] = $j["\($root)/\($dir)/.uso/\($n).json"])) as $rec
   | ([$dated[] | . as $st | $rec[$st] | select(good($dir; $st)) | select(.server_id as $s | any($ids[]; . == $s or . == "*"))] | sort_by(.seq, .state) | reverse) as $all
   | ($dated - ($all | map(.state))) as $unclear
   | ([($confirm[$dir] // 0 | if whole then floor else 0 end)] + ($all | map(.confirmed // 0)) | max) as $conf
   | ($all | map(select(.suspect != null and .seq > $conf) | .seq)) as $open
   | ($open | min) as $first | ($open | max) as $last
   | (if $norecord then ($all | .[0:1] | map(.run)) else [] end + $unclean) as $bad
   | ($all | map(. + {doubt: (.run as $r | any($bad[]; . == $r)), frozen: ($first != null and .seq < $first), open: (.seq as $q | any($open[]; . == $q))})) as $all
   | def stay: if ($dir | kind_of) == "vm" then keep_vm($d; $w; $m; $n) else keep($d; $w; $m) end;
     ([$all[] | select($first != null and .seq >= $first and .seq < $last)] | stay) as $k1
   | ([$all[] | select($first == null or .seq >= $last)] | stay) as $k2
   | (reduce $all[] as $s ({on: true, k: []}; if .on then .k += [$s.state] | .on = ($s.doubt or ($s.run == $run and ($s.full != true))) else . end) | .k) as $safe
   | ($all | map(. + {drop: ((.frozen or (.open and (.seq == $first or .seq == $last)) or (.state as $x | any(($k1 + $k2 + $safe)[]; . == $x))) | not)})) as $all
   | {dir: $dir, kind: ($dir | kind_of), name: ($all[0].unit.name // null), place: ($all[0].unit.place // false), confirmed: $conf,
      newest: ($all[0].state // null), good: (if $last == null then null else ([$all[] | select(.seq < $last)][0].state // null) end),
      next: ([$rec[] | objects | .seq | select(whole and . < 1e12)] | (max // 0) + 1),
      states: $all, unclear: ($unclear | sort), odd: ($u | map(select(.[0] == "X") | .[2])), weg: ($weg | sort),
      stale: [$rec | keys[] | select(. != "neu") | . as $n | select(($dated | index([$n])) == null)
              | select($neu or any($weg[]; . == "weg-\($n)" or startswith("weg-\($n).")))
              | select($rec[$n] | good($dir; $n)) | select($rec[$n].server_id as $s | any($ids[]; . == $s or . == "*"))],
      neu: (if $neu | not then null else ($rec.neu | if type == "object" and .v == 1 and (.phase == "clone" or .phase == "copy") and (.checkpoint | whole)
            and (.copy_from | whole) and (.started | whole) and (.tries | whole) and (.seq | whole) and (.run | clean_name) and (.clean | type == "boolean") and (.base == null or (.base | stname))
            and (.server_id as $s | any($ids[]; . == $s or . == "*")) then . else {phase: "unknown"} end) end),
      neu_record: ($rec | has("neu"))}]'
# files_look [<unit>] -> $FL_TMP/units.json (all units, or the one read anew and put back among the others); 1: not to be read
files_look() {
    local only="${1:-}" d w m n="${TGT[$FL_ID|keep_vms]:-$UB_TGT_KEEP_VMS}"
    read -r d w m <<<"${TGT[$FL_ID|keep]:-$UB_TGT_KEEP}"
    d=$(( 10#$d )); w=$(( 10#$w )); m=$(( 10#$m ))             # «7 08 09» is valid in targets.ini, no octal number
    files_do "$UB_FILES_READ" _fl_scan "$FL_ROOT" "$FL_TMP/scan" "$only" || return 1
    jq -nc --rawfile list "$FL_TMP/scan.list" --slurpfile js "$FL_TMP/scan.json" --arg root "$FL_ROOT" --argjson ids "$FL_IDS" --arg run "$TS" \
        --argjson d "$d" --argjson w "$w" --argjson m "$m" --argjson n "$n" --argjson confirm "$FL_CONFIRM" --argjson unclean "$FL_UNCLEAN" --argjson norecord "$FL_NORECORD" \
        "$UB_FILES_JUDGE" >"$FL_TMP/judged.json" 2>>"${LOG_FILE:-/dev/null}" || return 1
    if [[ -z "$only" ]]; then
        mv -f "$FL_TMP/judged.json" "$FL_TMP/units.json"
        jq -nRc '[inputs | split("\t") | select(.[0] == "X")] | length' "$FL_TMP/scan.list" >"$FL_TMP/odd"
    else
        jq -c --arg u "$only" --slurpfile n "$FL_TMP/judged.json" '[.[] | select(.dir != $u)] + $n[0]' "$FL_TMP/units.json" >"$FL_TMP/units.new" \
            && mv -f "$FL_TMP/units.new" "$FL_TMP/units.json"
    fi
}
files_unit_json() { jq -c --arg u "$1" '(.[] | select(.dir == $u)) // empty' "$FL_TMP/units.json"; }

# _fl_away <unit> <dated name> <new name> - a state out of sight: renamed first, then its record. Cut off in between, the next
# run finds weg-<date> and finishes
_fl_away() {
    local U="$1" s="$2" w="$3"
    [[ -d "$U/$s" && ! -L "$U/$s" && -d "$U/.uso" && ! -L "$U/.uso" && ! -e "$U/.uso/$w" && ! -L "$U/.uso/$w" ]] && _fl_alive || return 1
    mv -nT -- "$U/$s" "$U/.uso/$w" && [[ ! -e "$U/$s" && -d "$U/.uso/$w" ]] || return 1
    sync -- "$U" "$U/.uso" && _fl_alive || return 1
    rm -f -- "$U/.uso/$s.json" && sync -- "$U/.uso"
}
# _fl_neu_away <unit> <new name> - an unfinished copy dropped: renamed before anything in it goes (a half-deleted one is never
# continued), its record with it
_fl_neu_away() {
    local U="$1" w="$2"
    [[ -d "$U/.uso" && ! -L "$U/.uso" ]] && _fl_alive || return 1
    if [[ -d "$U/.uso/neu" && ! -L "$U/.uso/neu" ]]; then
        [[ ! -e "$U/.uso/$w" && ! -L "$U/.uso/$w" ]] || return 1
        mv -nT -- "$U/.uso/neu" "$U/.uso/$w" && [[ ! -e "$U/.uso/neu" ]] || return 1
    fi
    sync -- "$U/.uso" && rm -f -- "$U/.uso/neu.json" "$U/.uso/neu.json.tmp" && sync -- "$U/.uso"
}
# THE RESERVE. On a disk full to its last blocks XFS gives a rename «No space left» (measured) - and a delete begins with one: nothing
# could ever go again. A few blocks are kept for that moment: unlinking always works. Made again by the next run with room
# The user may delete it. A link, a folder or another file of that name is not ours: never touched, the disk then has no reserve (said)
# _fl_reserve_is <file> - ours and really there: a plain file of exactly that size with all its blocks
_fl_reserve_is() {
    local z b bs
    [[ -f "$1" && ! -L "$1" ]] && read -r z b bs <<<"$(stat -c '%s %b %B' -- "$1" 2>/dev/null)" && [[ "$z" == "$UB_FILES_RESERVE_SIZE" ]] && (( b * bs >= z ))
}
_fl_reserve() {
    _fl_reserve_is "$1" && return 0
    if [[ -L "$1" || -e "$1" ]]; then       # cut off while it was made (empty), or its blocks are missing (a disk copied file by file): made again
        [[ -f "$1" && ! -L "$1" && "$(stat -c '%s' -- "$1")" =~ ^(0|"$UB_FILES_RESERVE_SIZE")$ ]] || { echo "something else has the name ${1##*/} - it is left as it is"; return 1; }
        rm -f -- "$1" || return 1
    fi
    fallocate -l "$UB_FILES_RESERVE_SIZE" -- "$1" && sync -- "$1" && return 0
    if [[ -f "$1" && ! -L "$1" ]]; then rm -f -- "$1"; fi
    return 1
}
_fl_reserve_use() { _fl_reserve_is "$1" && rm -f -- "$1" && sync -f -- "${1%/*}"; }
# files_rename <_fl_away | _fl_neu_away> <its arguments> - the first step of a delete; the disk full: once more without the reserve
files_rename() {
    files_write "$@" && return 0
    [[ -z "$FL_GIVE" ]] && grep -q 'No space left on device' "$FL_TMP/do" || return 1
    files_write _fl_reserve_use "$FL_MP/$UB_FILES_RESERVE" || return 1
    log "  (the disk is full to the last block - the reserve kept for deleting is used)"
    files_write "$@"
}
_fl_weg_free() { local U="$1" w="$2" i=0 n="$2"; while [[ -e "$U/.uso/$n" || -L "$U/.uso/$n" ]]; do i=$((i+1)); n="$w.$i"; done; printf '%s' "$n" >"$3"; }
files_weg_name() { files_do "$UB_FILES_DO" _fl_weg_free "$1" "$2" "$FL_TMP/weg" && FW="$(cat "$FL_TMP/weg")" && [[ -n "$FW" ]]; }
_fl_stale() { local U="$1"; shift; local n; for n in "$@"; do rm -f -- "$U/.uso/$n.json" || return 1; done; sync -- "$U/.uso"; }
# _fl_rm <folder> - THE deleter: only ever something renamed to weg-... in a unit's .uso of the open target
_fl_rm() { _fl_alive && [[ -d "$1" && ! -L "$1" ]] || return 0; rm -rf --one-file-system -- "$1"; }
files_rm() { # files_rm <unit dir> <weg-...>
    local U="$FL_ROOT/$1" w="$2"
    [[ -n "$FL_ROOT" && "$1" =~ ^((Shares|Apps|VMs)/[^/]+|Flash)$ && "$1" != */. && "$1" != */.. && "$w" =~ ^weg-[0-9a-z_.-]+$ ]] || return 1
    files_there || return 1
    files_job "deleting old copies on the USB disk" _fl_rm "$U/.uso/$w" && return 0
    [[ -n "$FL_GIVE" ]] || { log "  $1: something old could not be deleted as a whole (see $LOG_FILE) - the next run goes on: $(head -n 1 "$FL_TMP/err")"; FL_KEPT="${FL_KEPT:-$1}"; }
    return 1
}
# files_drop <unit dir> <date> - one state deleted
files_drop() {
    files_there && files_weg_name "$FL_ROOT/$1" "weg-$2" || return 1
    if ! files_rename _fl_away "$FL_ROOT/$1" "$2" "$FW"; then
        [[ -n "$FL_GIVE" ]] || files_gone || { log "  $1: the state $2 could not be put away - it stays"; FL_KEPT="${FL_KEPT:-$1}"; }
        return 1
    fi
    files_rm "$1" "$FW"
}
# files_neu_drop <unit dir> - its unfinished copy deleted
files_neu_drop() {
    files_there && files_weg_name "$FL_ROOT/$1" "weg-neu" || return 1
    files_rename _fl_neu_away "$FL_ROOT/$1" "$FW" || return 1
    unset 'FL_BEGUN[$1]'
    files_rm "$1" "$FW"
}
# files_retention [<unit dir>] -> the retention in words for the log: that unit's, without one both
files_retention() {
    local k="${TGT[$FL_ID|keep]:-$UB_TGT_KEEP} days, weeks, months" v="${TGT[$FL_ID|keep_vms]:-$UB_TGT_KEEP_VMS} full copies"
    case "${1:-}" in VMs/*) printf '%s' "$v" ;; "") printf '%s; of a VM %s' "$k" "$v" ;; *) printf '%s' "$k" ;; esac
}
# files_keep_asked - 0: the disk was taken over with states on it, and nobody has said yet how long they stay (state/target-<id>/keep-ask.json
# {v: 1, fs_uuid}, the office writes it and takes it off with «Retention»; 2.99.12). A file that can't be read counts as asked
files_keep_asked() {
    local f="$UB_STATE/target-$FL_ID/keep-ask.json"
    [[ -f "$f" ]] && jq -e --arg u "${TGT[$FL_ID|fs_uuid]:-}" 'if type == "object" and (.fs_uuid | type) == "string" then (.fs_uuid | ascii_downcase) == ($u | ascii_downcase) else true end' "$f" >/dev/null 2>&1
    case $? in 0) return 0 ;; 1) return 1 ;; *) [[ -f "$f" ]] ;; esac
}
# files_ask_say - the first way out of a disk that fills up while nobody has said how long its states stay: said before the others (`ask`)
files_ask_say() { ! files_keep_asked || printf '%s' " First set how long its states stay (Mr. Backupsy, the target's row): until then no run deletes an old one, so it fills up."; }
# files_prune [<unit dir>] - what earlier runs left half deleted, then the retention; of every unit, also of those no longer
# backed up. A room that is short never shortens it
files_prune() {
    local dir what n k=0 asked=0
    while IFS=$'\t' read -r what dir n; do
        [[ -n "$what" ]] || continue
        [[ -z "${1:-}" || "$dir" == "$1" ]] || continue
        [[ -z "$FL_GIVE" ]] || break
        case "$what" in
            stale) files_there && files_write _fl_stale "$FL_ROOT/$dir" "$n" ;;
            weg)   files_rm "$dir" "$n" ;;
            drop)  if files_keep_asked; then asked=$((asked+1)); continue; fi
                   files_drop "$dir" "$n" && { k=$((k+1)); log_file "  $dir: the state $n deleted (retention: $(files_retention "$dir"))"; } ;;
        esac
    done <<<"$(jq -r '(.[] | .dir as $d | (.stale[] | ["stale", $d, .]), (.weg[] | ["weg", $d, .])), (.[] | .dir as $d | .states | reverse[] | select(.drop) | ["drop", $d, .state])
        | "\(.[0])\t\(.[1])\t\(.[2])"' "$FL_TMP/units.json")"
    (( k == 0 )) || log "  $k old state(s) deleted (retention: $(files_retention "${1:-}"))"
    (( asked == 0 )) || log "  $asked old state(s) stay: this disk was taken over, and its retention is not confirmed yet - nothing is deleted on it until it is (Mr. Backupsy, the target's row)"
    [[ -z "$FL_GIVE" ]]
}

# --- The session: did the disk's last time end cleanly? -------------------------------------------------------------------
# state/target-<id>/session.json {v: 1, fs_uuid, run, open, unclean: [runs], trusted: [runs], disks: {<disk id>: {run, open, unclean, trusted, tokens, seen}}}:
# written (and fsynced) before anything on the disk changes, closed only after a real unmount of a disk that was there. One still
# open when the next begins: that run's states are in doubt. unclean keeps the runs whose states, or unfinished copies, are still
# on the disk. No such file (a data folder set back, a new server) but states on the disk: the newest of each unit and its
# unfinished copy are in doubt.
# THE END OF A RUN, NOTED BESIDE ITS STATES (review K4, round 5): a session that ended well (its last sync came through) notes its run in
# <folder>/.uso-ended.json {v: 1, runs: [{run, server_id}]} - whatever else on the disk is still in doubt, and whichever server opens it next.
# It is only ever SAID: whoever opens the disk without notes of it compares its newest states all the same and keeps the older ones for them,
# as above - but those of a run noted there are `trusted` (kept beside unclean; never called «in doubt» in states.json, nor on Mr. Restori's
# page). A run cut off never gets there. Up to round 4 the disk's marker said it (`closed`, one word for the whole disk, taken off by every
# session that wrote): the next server saw the end of the one before only while nothing else was in doubt. That word is only taken off now.
# ONE TARGET, SEVERAL DISKS: two disks that are copies of each other (cloned block by block: the same filesystem UUID, the same
# marker) and used in turn are one target - and the doubt of one must never be dropped because the other was here. So every disk
# has an id of its own in its marker (disk_id, 16 hex; made when the office formats it, or by the first run of this engine on it) and a
# token that changes every time a run opens it (the server notes the new one first, then the marker gets it). The session is kept
# per disk id. A disk whose token is not the one noted is a copy of that disk: it gets an id of its own, the newest state of each
# of its units is compared, and the other disk's entry stays as it is. A disk without an id once another disk of the target has
# one: the same doubt. The top-level fields are the last disk's (an older engine reads only those). At most 16 disks are kept.
# A disk these notes don't know gets its entry only once its marker could be written (FL_DISK_NEW): on a full one each night would note a new id
# that never got there, and push the other disks' entries out. Until then the top-level fields have its session, and it is compared anew each time
# WHY THE TOKEN IS NOT THE ONE NOTED: a copy - or these notes were set back (the office's data restored or rolled back: its newest backup is from
# before that run opened the disk). Both count the openings (`opens`): the disk's marker behind the notes = a copy, the notes behind the marker =
# set back; the same, or a marker without it: not to be told, both are said
UB_FILES_DISKS=16
# files_rand -> 16 hex
files_rand() { od -An -N8 -tx1 /dev/urandom | tr -d ' \n'; }
files_session_write() { # files_session_write <open true|false> <unclean> [<tokens, JSON>; none: kept]
    local d="$UB_STATE/target-$FL_ID" tmp old='{}'
    tmp="$d/.session.json.$$"
    [[ -f "$d/session.json" && ! -L "$d/session.json" ]] && old="$(files_session_disks "$d/session.json")"
    [[ -n "$old" ]] || old='{}'
    if jq -nc --arg u "${TGT[$FL_ID|fs_uuid]:-}" --arg run "$TS" --argjson open "$1" --argjson unclean "$2" --argjson old "$old" --arg disk "$FL_DISK" \
            --argjson tok "${3:-null}" --argjson n "$FL_OPENS" --argjson new "$([[ -n "$FL_DISK_NEW" ]] && echo true || echo false)" --argjson now "$(date +%s)" --argjson max "$UB_FILES_DISKS" \
            --argjson tr "${FL_TRUSTED:-[]}" \
            '($tr - ($tr - $unclean)) as $trusted
             | {v: 1, fs_uuid: $u, run: $run, open: $open, unclean: $unclean, trusted: $trusted,
              disks: ($old + if $new then {} else {($disk): {run: $run, open: $open, unclean: $unclean, trusted: $trusted, tokens: ($tok // $old[$disk].tokens // []), opens: $n, seen: $now}} end
                      | to_entries | sort_by(-.value.seen) | .[0:$max] | from_entries)}' >"$tmp" 2>/dev/null; then
        chmod 600 "$tmp"; timeout 60 sync -- "$tmp"; mv -fT -- "$tmp" "$d/session.json" && { timeout 60 sync -- "$d"; return 0; }
    fi
    rm -f "$tmp"
    return 1
}
# files_session_disks <session.json> -> its disks, each in exactly its shape ({} without)
files_session_disks() {
    jq -c 'if type == "object" and (.disks | type) == "object" then .disks else {} end
        | with_entries(select((.key | test("^[0-9a-f]{16}$")) and (.value | type == "object" and (.run | type) == "string" and (.unclean | type) == "array"
                               and (.tokens | type) == "array" and (.seen | type) == "number")))' "$1" 2>/dev/null
}
files_session_read() { # -> FL_UNCLEAN, FL_TRUSTED, FL_NORECORD, FL_DISK, FL_DISK_WAS, FL_DISK_OLD, FL_DISK_WHY, FL_TOKEN, FL_OPENS (the marker read into $FL_TMP/marker)
    local f="$UB_STATE/target-$FL_ID/session.json" s="" mid="" mtok="" mn=0 m='{}' was no why n
    FL_UNCLEAN='[]'; FL_TRUSTED='[]'; FL_NORECORD=true; FL_DISK=""; FL_DISK_WAS="new"; FL_DISK_OLD=""; FL_DISK_WHY=""; FL_DISK_NEW=""; FL_TOKEN=""; FL_OPENS=0
    # the marker is what stands on the disk: each field only in its exact shape, by jq and once more here, a wrong one as if it weren't
    # there; US between them, so that nothing inside one moves the next
    IFS=$'\x1f' read -r mid mtok mn <<<"$(jq -r 'def n: if type == "number" and . > 0 and . < 1e12 and . == floor then floor else 0 end;
        def id: if type == "string" and test("^[0-9a-f]{16}$") then . else "" end;
        select(type == "object") | "\(.disk_id | id)\u001f\(.token | id)\u001f\(.opens | n)"' "$FL_TMP/marker" 2>/dev/null)"
    [[ "$mid" =~ ^[0-9a-f]{16}$ ]] || mid=""
    [[ "$mn" =~ ^(0|[1-9][0-9]{0,11})$ ]] || mn=0
    [[ "$mtok" =~ ^[0-9a-f]{16}$ ]] && FL_TOKEN="$mtok"
    [[ -n "$mid" ]] || FL_DISK_WAS="legacy"
    if [[ -f "$f" && ! -L "$f" ]]; then
        m="$(files_session_disks "$f")"; [[ -n "$m" ]] || m='{}'
        s="$(jq -r --arg u "${TGT[$FL_ID|fs_uuid]:-}" --arg d "$mid" --arg t "$FL_TOKEN" --argjson mn "$mn" --argjson m "$m" '
            def n: if type == "number" and . > 0 and . < 1e12 and . == floor then floor else 0 end;
            def runs: [.unclean[] | strings] + (if .open == false then [] else [.run] end);
            def trusted: [.trusted[]? | strings | select(test("^[0-9A-Za-z_.-]{1,64}$"))];
            select(type == "object" and .v == 1 and .fs_uuid == $u and (.run | type) == "string" and (.unclean | type) == "array")
            | if $d == "" then {was: "legacy", no: (($m | length) > 0), u: runs, t: trusted}
              elif $m[$d] == null then {was: "new", no: true, u: runs, t: trusted}
              elif $t != "" and any($m[$d].tokens[]; . == $t) then {was: "same", no: false, u: ($m[$d] | runs), t: ($m[$d] | trusted)}
              else {was: "clone", no: true, u: ($m[$d] | runs), t: ($m[$d] | trusted)} end
            | ($m[$d].opens | n) as $sn
            | "\(.was) \(.no) \(if $mn == 0 or $sn == 0 or $mn == $sn then "unknown" elif $mn < $sn then "copy" else "set_back" end) \($sn) \(.t | unique | tojson) \(.u | unique | tojson)"' "$f" 2>/dev/null)"
        if [[ -n "$s" ]]; then
            read -r was no why n FL_TRUSTED FL_UNCLEAN <<<"$s"; FL_DISK_WAS="$was"; FL_NORECORD="$no"
            [[ "$n" =~ ^[0-9]{1,12}$ ]] && FL_OPENS="$n"
            [[ "$was" != "clone" ]] || FL_DISK_WHY="$why"
        fi
    fi
    # the disk and the notes count on from whichever knows more: an engine before this count, or the office, wrote one of them without it. A copy's
    # new id begins at 0
    (( FL_OPENS >= mn )) || FL_OPENS="$mn"
    [[ "$FL_DISK_WAS" != "clone" ]] || FL_OPENS=0
    [[ "$FL_DISK_WAS" == "same" ]] || FL_DISK_NEW=1
    case "$FL_DISK_WAS" in
        same)  FL_DISK="$mid" ;;
        clone) FL_DISK_OLD="$mid"; FL_DISK="$(files_rand)" ;;
        *)     FL_DISK="${mid:-$(files_rand)}" ;;
    esac
    [[ "$FL_DISK" =~ ^[0-9a-f]{16}$ ]]
}
# files_session_open - after the first look at the disk (files_look): the runs in doubt kept, this one entered, the disk's new
# token noted on the server (of a disk the notes know) and then written into its marker. 1 = not noted on the server, 2 = the marker could not be written
files_session_open() {
    local tok old="[]" both ended
    # a disk these notes don't know: the newest state of each unit in doubt, and its unfinished copy - also when the run that wrote it
    # noted its clean end beside its states (another server's states, a disk taken over): compared all the same, and the states before it
    # kept for it (round 4: that note never stands in for either). Of the runs in doubt only for want of notes, those noted so are trusted:
    # never called «in doubt» (round 5) - a run this server's own notes hold in doubt stays so, whatever the disk says. A note counts for a run
    # only while every state of that run on the disk is of the server it names
    ended="$(jq -sc 'first | if type == "object" and .v == 1 and (.runs | type) == "array" then [.runs[] | objects | select((.run | type) == "string" and (.server_id | type) == "string")] else [] end' \
        "$FL_TMP/ended" 2>/dev/null)"
    [[ -n "$ended" ]] || ended='[]'
    both="$(jq -r --argjson old "$FL_UNCLEAN" --argjson tr "$FL_TRUSTED" --argjson no "$FL_NORECORD" --argjson ended "$ended" \
        '([.[] | .neu.run? // empty | strings]) as $neu | ([.[].states[].run] + $neu | unique) as $on
         | def here: [.[] | . as $r | select(any($on[]; . == $r))];
         ([.[].states[0].run // empty] | unique) as $newest
         | ([.[].states[] | {run, server_id}]) as $st
         | [$ended[] | . as $e | select([$st[] | select(.run == $e.run)] | length > 0 and all(.server_id == $e.server_id)) | .run] as $noted
         | ((if $no then $newest + $neu else [] end) + $old | unique | here) as $u
         | ([$tr[] | . as $r | select(any($old[]; . == $r))] + (if $no then $newest - $old - $neu | map(. as $r | select(any($noted[]; . == $r))) else [] end) | unique | here) as $t
         | "\($u | tojson)\n\($t | tojson)"' "$FL_TMP/units.json")" || return 1
    # two lines: a run's name may hold a blank (a record another tool wrote, review K3 of round 5)
    { read -r FL_UNCLEAN; read -r FL_TRUSTED; } <<<"$both"
    [[ -n "$FL_UNCLEAN" && -n "$FL_TRUSTED" ]] || return 1
    tok="$(files_rand)"; [[ "$tok" =~ ^[0-9a-f]{16}$ ]] || return 1
    [[ "$FL_DISK_WAS" != "same" ]] || old="[\"$FL_TOKEN\"]"
    FL_NORECORD=false; FL_OPENS=$(( FL_OPENS + 1 ))
    files_session_write true "$FL_UNCLEAN" "$(jq -c --arg t "$tok" '. + [$t]' <<<"$old")" || return 1
    # `closed`, the disk's word of a clean end up to round 4, goes with the new token: nobody reads it any more (round 5)
    jq -c --arg d "$FL_DISK" --arg t "$tok" --argjson n "$FL_OPENS" '. + {disk_id: $d, token: $t, opens: $n} | del(.closed)' "$FL_TMP/marker" >"$FL_TMP/marker.new" 2>/dev/null \
        && (( $(stat -c %s -- "$FL_TMP/marker.new") <= 4096 )) || return 1
    if ! files_write _fl_put "$FL_TMP/marker.new" "$FL_MP/$UB_TGT_MARKER"; then
        [[ -z "$FL_GIVE" ]] || return 2
        # a full disk: once more with the room of the reserve (it is made again after the retention)
        if _fl_reserve_is "$FL_MP/$UB_FILES_RESERVE" && files_write _fl_reserve_use "$FL_MP/$UB_FILES_RESERVE" && files_write _fl_put "$FL_TMP/marker.new" "$FL_MP/$UB_TGT_MARKER"; then
            log "  (the disk is full to the last block - the reserve kept for deleting is used: its marker renewed in that room, the rest of it left for deleting)"
        else
            [[ -z "$FL_GIVE" ]] || return 2
            rm -f "$FL_TMP/marker.new"                  # a .tmp it left on the disk goes with the next write (_fl_put)
            # a full disk (the reserve is for deleting): the old token stays good beside the new one; a disk the notes don't know stays one
            log "  (the disk's marker could not be renewed: $(head -c 200 "$FL_TMP/do" | tr '\n' ' ') - it keeps its token for now)"
            return 0
        fi
    fi
    FL_DISK_NEW=""
    files_session_write true "$FL_UNCLEAN" "[\"$tok\"]" || return 1
    return 0
}
# files_ended_note - the end of a session that went well (its last sync came through): its run noted in <folder>/.uso-ended.json beside
# its states, so that whoever opens the disk next - this server or another one that takes it over - does not call them in doubt for want
# of notes (review K4, round 5; compared all the same, round 4). Written last, after that sync; whatever else on the disk is in doubt.
# Never for a run that was refused, cut off, given up or whose writing was not heard to its end, never while only deleting (target_forget).
# The runs of which no state is left go out of it
files_ended_note() {
    local id="$FL_ID" old
    [[ -n "$FL_SESSION" && -z "$FL_FORGET" && -z "$FL_UNSURE" && -z "$FL_GIVE" && -z "${TGT_DISK[$id|lost]:-}" && -z "${TGT_DISK[$id|refused]:-}" ]] || return 0
    array_stopping && return 0
    jq -e --arg r "$TS" 'any(.[].states[]; .run == $r)' "$FL_TMP/units.json" >/dev/null 2>&1 || return 0
    old="$(jq -sc 'first | if type == "object" and .v == 1 and (.runs | type) == "array" then [.runs[] | objects | select((.run | type) == "string" and (.server_id | type) == "string") | {run, server_id}] else [] end' \
        "$FL_TMP/ended" 2>/dev/null)"
    [[ -n "$old" ]] || old='[]'
    jq -c --argjson old "$old" --arg r "$TS" --arg s "$FL_SERVER" --argjson max "$UB_FILES_ENDED_MAX" \
        '([.[].states[].run] | unique) as $on | {v: 1, runs: ([$old[] | select(.run as $x | $x != $r and any($on[]; . == $x))] + [{run: $r, server_id: $s}] | .[-$max:])}' \
        "$FL_TMP/units.json" >"$FL_TMP/ended.new" 2>/dev/null || { rm -f "$FL_TMP/ended.new"; return 0; }
    if ! files_write _fl_put "$FL_TMP/ended.new" "$FL_ROOT/$UB_FILES_ENDED"; then
        log "  (the clean end of this run could not be noted on the disk - whoever opens it next without notes calls its newest states in doubt)"
    fi
    rm -f "$FL_TMP/ended.new"
    return 0
}
# files_let_go - the end of the step, also of one cut off (files_stop): one last sync of our own - it is the one that hears of a
# write lost after the last commit -, the disk closed, the session with it. WHETHER THE DISK MAY BE UNPLUGGED is said and recorded by
# target_storage_close alone. Its sync would come after ours and hear nothing any more of what ours was told (the kernel says
# it once), or of what nobody heard because the sync was ended: it gets our word for it, |lost
files_let_go() {
    local id="$FL_ID" name="${TGT[$FL_ID|name]:-$FL_ID}" sync_ok="" un="$FL_UNCLEAN" d had="$FL_GIVE"
    if [[ -n "${TGT_DISK[$id|refused]:-}" ]]; then
        :                                         # refused by its marker: nothing of this run went there, nothing to sync - a dying disk is not waited for (review W3)
    elif [[ -n "${TGT_DISK[$id|mounted]:-}" && -z "$FL_GIVE" ]] && ! array_stopping; then
        files_sync && sync_ok=1
        [[ -z "$sync_ok" ]] || files_ended_note
    elif [[ "$FL_GIVE" == "full" && -n "${TGT_DISK[$id|mounted]:-}" ]] && ! array_stopping; then
        if files_write sync -f -- "$FL_MP"; then sync_ok=1; elif [[ "$FL_GIVE" == "full" ]]; then files_gone || FL_GIVE="sync"; fi
    fi
    if [[ "$FL_GIVE" == "sync" ]]; then
        TGT_DISK[$id|lost]=1
        if [[ "$had" != "sync" || "${TGT_OK[$id]:-}" != "disk_error" ]]; then          # heard only here, or while the run was stopped
            err_code target_files_sync "Target '$name': the disk did not keep something that was written to it - what this run copied is compared again in the next one. Check the disk and its cable" id="$id" name="$name"
            TGT_RESULT[$id]="failed"; TGT_OK[$id]="disk_error"
        fi
    elif [[ -n "$FL_UNSURE" && "$FL_GIVE" != "yanked" ]]; then
        TGT_DISK[$id|lost]=1
        log "  Target '$name': writing to its disk was cut off before the disk had answered - it is not known whether it has everything; the next run compares what this one copied"
    fi
    [[ "${TGT_RESULT[$id]:-}" == "running" || -n "$FL_FORGET" ]] || { TGT_FINISHED[$id]="$(date +%s)"; target_result_write "$id"; }
    target_end "$id"
    files_unlock
    d="$UB_STATE/target-$id/disk.json"
    if [[ -n "$sync_ok" && -z "$FL_UNSURE" && -n "$FL_SESSION" ]] && jq -e '.safe_to_unplug == true and .present == true and .mounted == false' "$d" >/dev/null 2>&1; then
        files_session_write false "$un" || log "  (the session's end could not be noted - the next run compares what this one wrote)"
    fi
    FL_SESSION=""
    return 0
}

# --- The source: is everything there that should be? ----------------------------------------------------------------------
# Asked before the clone AND before the commit: a mount that vanished while rsync ran gives exit 0 and a copy without its files.
# FU_HELD = why the unit waits (a code), FU_HELD_V = the share, folder, disk or rule it is about
files_hold() { FU_HELD="$1"; FU_HELD_V="${2:-}"; FU_HELD_T="$3"; return 1; }
# files_ini -> a line for each array disk and pool Unraid has assigned (disks.ini): name, type, fsStatus, fsType, uuid, deviceSb, spundown, with \x1f
# between them; 1: not to be read. A pool's further members have no fsStatus of their own, an empty slot says DISK_NP
files_ini() {
    [[ -s "$UB_DISKS_INI" ]] || return 1
    awk -F= '
        function out() { if (name != "" && (type == "Data" || type == "Cache") && v["fsStatus"] != "" && v["status"] != "DISK_NP")
            printf "%s\037%s\037%s\037%s\037%s\037%s\037%s\n", name, type, v["fsStatus"], v["fsType"], v["uuid"], v["deviceSb"], v["spundown"] }
        /^\[/ { out(); name = type = ""; split("", v); next }
        { x = $0; sub(/^[^=]*=/, "", x); gsub(/^"|"[[:space:]]*$/, "", x); gsub(/\037/, "", x); v[$1] = x }
        $1 == "name" { name = x } $1 == "type" { type = x }
        END { out() }' "$UB_DISKS_INI"
}
# files_disks -> lines «name|type» of those that are NOT mounted; 1: the list can't be read
files_disks() { local r; r="$(files_ini)" || return 1; awk -F'\037' 'NF && $3 != "Mounted" { print $1 "|" $2 }' <<<"$r"; }

# CAN SOMETHING OF A SHARE LIE THERE? On a disk or pool that was mounted on this server once: yes, whatever the last state knew - the mover may have
# been there yesterday. On one that never was (a new disk, not formatted yet): no, and a backup that waits for it would wait for ever.
#   state/disks-seen.json {v: 1, disks: {<name>: {ids: [<its filesystem's UUID, a ZFS pool's guid>], since, by: mounted|status}}}
# written by every real run at its very start (also one that ends early or finds another at work), by the step itself, and by the office every time
# what is mounted changes (agent.sh disks_seen -> backup.sh --seen). A name never goes again: an empty or other filesystem under a known name looks the
# same as a broken one - held, and the user's word ends that. A known filesystem under a new name is known too.
# disks.ini has a uuid for pools only (a ZFS pool's guid). An array disk's comes from udev's notes in RAM, which wakes nothing; only when there is none from
# the disk itself, if it is awake. Without an id the name alone counts.
# WITHOUT THIS FILE (the first time) what Unraid shows must do: mounted, or formatted once (by: status). Never formatted is only what says «no file
# system», has no uuid and whose device (deviceSb) was read and is blank. Its fsType says nothing then: that is what the user chose for it, also before
# formatting. An array disk without a deviceSb can't be told; a pool without one is new if no type was chosen either. One that sleeps is not
# woken for it. In doubt: formatted once
UB_FILES_SEEN="$UB_STATE/disks-seen.json"
UB_DEV="${UB_DEV:-/dev}"; UB_UDEV_DATA="${UB_UDEV_DATA:-/run/udev/data}"
# files_state_edit <file in state/> <jq program> [jq options] - {v: 1, …} changed in place: one at a time (the office's look has no engine's lock), written beside
files_state_edit() {
    local f="$1" p="$2"
    shift 2
    (
        old=""; tmp="$f.new"
        exec 6>>"$UB_STATE/disks-seen.lock" && flock -w 30 6 || exit 1
        [[ ! -f "$f" || -L "$f" ]] || old="$(jq -c 'select(type == "object" and .v == 1)' "$f" 2>/dev/null)"
        [[ -n "$old" ]] || old='{}'
        new="$(jq -c "$@" "$p" <<<"$old" 2>/dev/null)" && [[ -n "$new" ]] || exit 1
        [[ "$new" != "$old" ]] || exit 0
        rm -f -- "$tmp" && printf '%s\n' "$new" >"$tmp" 2>/dev/null && chmod 600 "$tmp" && timeout 60 sync -- "$tmp" && mv -fT -- "$tmp" "$f" && exit 0
        rm -f -- "$tmp"; exit 1
    )
}
# files_seen_read -> FL_SEEN; 1: there is no such memory
files_seen_read() {
    local out l n
    FL_SEEN=()
    [[ -f "$UB_FILES_SEEN" && ! -L "$UB_FILES_SEEN" ]] || return 1
    out="$(jq -r 'select(type == "object" and .v == 1 and (.disks | type) == "object") | "ours",
        (.disks | to_entries[] | select((.key | test("^[^\u0000-\u001f]{1,64}$")) and (.value | type) == "object")
         | "\(.key)\u001f\([.value.ids? // [] | arrays | .[] | strings | select(test("^[A-Za-z0-9-]{4,64}$"))] | join(" "))")' "$UB_FILES_SEEN" 2>/dev/null)"
    [[ "${out%%$'\n'*}" == "ours" ]] || return 1
    while IFS= read -r l; do
        n="${l%%$'\x1f'*}"
        [[ "$l" != *$'\x1f'* || -z "$n" ]] || FL_SEEN[$n]="${l#*$'\x1f'}"
    done <<<"$out"
    return 0
}
# files_udev_id <device> -> FI: its filesystem's id as udev noted it - the disk itself is not touched. 1: no such note
files_udev_id() {
    local b d
    FI=""
    [[ "$1" == /* ]] || return 1
    b="$(readlink -f -- "$1")"; b="${b##*/}"              # /dev/mapper/md1p1 is dm-0
    d="$(cat "$UB_SYS_BLOCK/${b:-none}/dev" 2>/dev/null)"
    [[ "$d" =~ ^[0-9]+:[0-9]+$ ]] || return 1
    FI="$(sed -n 's/^E:ID_FS_UUID=//p' "$UB_UDEV_DATA/b$d" 2>/dev/null | tail -n 1)"
    [[ "$FI" =~ ^[A-Za-z0-9-]{4,64}$ ]] || { FI=""; return 1; }
}
# _fl_fs_id <device> - 2 only for one that could be read, where blkid finds nothing and the first 128 KB are blank (blkid says 2 for a disk it can't
# open, too, and for a filesystem whose first block is broken)
_fl_fs_id() {
    local rc
    [[ -b "$1" ]] && head -c 131072 -- "$1" >/dev/null || return 1
    blkid -p -o value -s UUID -- "$1"; rc=$?
    (( rc == 2 )) || return "$rc"
    [[ "$(head -c 131072 -- "$1" | LC_ALL=C tr -d '\000' | wc -c)" =~ ^[[:space:]]*0$ ]] && return 2
    return 1
}
# files_fs_id <device, or a ZFS pool's name> -> FI: its filesystem's id, from the disk. 0: told; 2: it is blank; 1: not to be told
files_fs_id() {
    local tmp rc
    FI=""
    [[ -n "$1" ]] && tmp="$(mktemp /tmp/uso-disk.XXXXXX)" || return 1
    if [[ "$1" == /* ]]; then ub_left_run 20 "$tmp" _fl_fs_id "$1"; rc=$?
    else ub_left_run 20 "$tmp" zpool get -H -o value guid "$1"; rc=$?; (( rc != 2 )) || rc=1; fi
    FI="$(grep -xE '[A-Za-z0-9-]{4,64}' "$tmp" | tail -n 1)"; rm -f -- "$tmp"      # a warning may stand there too
    (( rc == 0 )) && [[ "$FI" =~ ^[A-Za-z0-9-]{4,64}$ ]] && return 0
    FI=""
    (( rc == 2 )) && return 2
    return 1
}
# files_seen_look -> FL_SEEN, the memory brought up to date; the user's yes for a disk ends once it is mounted. 1: it could not be noted.
# A sleeping disk is asked nothing
files_seen_look() {
    local rows n t st ft id dev asleep mem=1 settled=1 how add="" new="" x rc=0
    local -a over=()
    files_meant_read
    files_seen_read || mem=""
    rows="$(files_ini)" || return 1
    while IFS=$'\x1f' read -r n t st ft id dev asleep; do
        [[ -n "$n" ]] || continue
        [[ "$id" =~ ^[A-Za-z0-9-]{4,64}$ ]] || id=""
        [[ "$dev" =~ ^[A-Za-z0-9_-]+$ ]] || dev=""
        case "$st" in
            Mounted)
                how=mounted
                ! files_meant "base:$n" || over+=( "base:$n" )
                if [[ -z "$id" ]]; then
                    x="$(findmnt -rvno SOURCE --mountpoint "$UB_MNT/$n" 2>/dev/null | tail -n 1)"
                    [[ -n "$x" || -z "$dev" || "$ft" == luks* ]] || x="$UB_DEV/$dev"
                    files_udev_id "$x" || [[ -n "${FL_SEEN[$n]:-}" || "$asleep" == "1" ]] || files_fs_id "$x"
                    id="$FI"
                fi ;;
            Unmountable*)
                how=status
                [[ -z "${FL_SEEN[$n]+x}" ]] || continue
                if [[ -n "$mem" ]]; then                   # a name nobody knows: the filesystem may be known, from another slot
                    [[ -n "$id" || -z "$dev" ]] || { files_udev_id "$UB_DEV/$dev" || [[ "$asleep" == "1" ]] || files_fs_id "$UB_DEV/$dev"; id="$FI"; }
                    [[ -n "$id" && " ${FL_SEEN[*]} " == *" $id "* ]] || continue
                elif [[ "${st,,}" == *"no file system"* && -z "$id" ]]; then
                    if [[ -n "$dev" && "$asleep" == "1" ]]; then files_udev_id "$UB_DEV/$dev"; id="$FI"       # never woken to look: in doubt
                    elif [[ -n "$dev" ]]; then files_fs_id "$UB_DEV/$dev"; (( $? != 2 )) || continue; id="$FI"
                    elif [[ "$t" == "Cache" && ( -z "$ft" || "$ft" == "auto" ) ]]; then continue; fi
                fi ;;
            *)                                             # being started, mounted or formatted: nobody knows yet
                settled=""
                [[ -n "$mem" ]] || FL_SEEN[$n]=""
                continue ;;
        esac
        x="${FL_SEEN[$n]-none}"
        [[ "$x" != "none" && ( -z "$id" || " $x " == *" $id "* ) ]] || { new=1; add+="$n"$'\x1f'"$id"$'\x1f'"$how"$'\n'; }
        [[ "$x" != "none" ]] || x=""
        [[ -z "$id" || " $x " == *" $id "* ]] || x+="${x:+ }$id"
        FL_SEEN[$n]="$x"
    done <<<"$rows"
    if [[ -n "$new" || -z "$mem" ]] && [[ -n "$mem$settled" ]]; then
        files_state_edit "$UB_FILES_SEEN" '.v = 1 | .disks = (reduce ($add | split("\n")[] | select(length > 0) | split("\u001f")) as $r (.disks | if type == "object" then . else {} end;
            .[$r[0]] = ((.[$r[0]] | if type == "object" and (.ids | type) == "array" then . else {ids: [], since: $now, by: $r[2]} end) | if $r[1] == "" then . else .ids = (.ids + [$r[1]] | unique) end)))' \
            --arg add "$add" --argjson now "$(date +%s)" || { rc=1; log "  (which disks this server has could not be noted)"; }
    fi
    if (( ${#over[@]} )); then
        log "  ${over[*]#base:} mounted again - «That's intended…» for it is over"
        files_meant_note del "${over[@]}" || rc=1
    fi
    return "$rc"
}
# files_seen_say - the hints of a run: what is assigned and not mounted, and nobody waits for
files_seen_say() {
    local l
    while IFS='|' read -r l _; do
        [[ -n "$l" ]] || continue
        if files_meant "base:$l"; then log "  ($l is not mounted - you said that's intended)"
        elif [[ -z "${FL_SEEN[$l]+x}" ]]; then log "  ($l has no file system yet: it was never mounted on this server, nothing of a share can lie there - nobody waits for it)"; fi
    done <<<"$(files_disks)"
    return 0
}
# files_disk_may <share> <disk or pool> <type> - Unraid may keep files of the share there (its cfg)
files_disk_may() {
    local f="$UB_SHARES_CFG/$1.cfg" inc exc use p1 p2
    [[ -f "$f" ]] || return 0                              # not to be told: it may
    get() { sed -n "s/^$1=\"\{0,1\}\([^\"]*\)\"\{0,1\}[[:space:]]*\$/\1/p" "$f" | tail -n 1; }
    inc=",$(get shareInclude),"; exc=",$(get shareExclude),"; use="$(get shareUseCache)"; p1="$(get shareCachePool)"; p2="$(get shareCachePool2)"
    unset -f get
    if [[ "$3" == "Cache" ]]; then [[ "$use" != "no" && ( "$2" == "$p1" || "$2" == "$p2" ) ]]; return; fi
    [[ "$use" != "only" && -z "$p2" ]] || return 1
    [[ "$exc" != *",$2,"* && ( "$inc" == ",," || "$inc" == *",$2,"* ) ]]
}
# files_mounted <share ...> -> FU_PRINT: where each is mounted tonight and what that is (device and inode), one line per mount -
# compared again before the commit. 1 = something of it isn't there (held)
files_mounted() {
    local s mp b cds cmp rel base x kids
    local -a need=()
    for s in "$@"; do
        [[ -n "${SHARE_MOUNTED[$s]:-}" ]] || { files_hold not_mounted "$s" "the share '$s' is not mounted"; FU_HELD_SAID="${SHARE_SAID[$s]:-}"; return 1; }
        while IFS= read -r mp; do [[ -n "$mp" ]] && need+=( "$mp" ); done < <(share_mount_points "$s")
        # every child dataset of the plan, also one that went away since - here its files would be deleted. But not one the share's snapshot has no
        # place for and never had: it lies inside something that is in no snapshot of ours (a VM set to off; child_in_gap, the run has warned)
        [[ "${SHARE_MOUNTED[$s]}" =~ ^(single|split)$ ]] || continue
        kids="$(plan_children "$s" | cut -d'|' -f3-)"
        while IFS='|' read -r b cds cmp; do
            [[ -n "$cds" ]] || continue
            base="${INV_BASE_PATH[$b]:-}/$s"; rel="${cmp#"$base"/}"
            x="$MOUNT_ROOT/$s"; [[ "${SHARE_MOUNTED[$s]}" != "split" ]] || x+="/$b"
            [[ ! -d "$x/$rel" ]] && child_in_gap "$base" "$cmp" "$kids" || need+=( "$x/$rel" )
        done < <(plan_children "$s")
    done
    FU_PRINT=""
    for mp in "${need[@]}"; do
        mountpoint -q "$mp" 2>/dev/null && x="$(stat -c '%d:%i' -- "$mp" 2>/dev/null)" && [[ -n "$x" ]] \
            || { files_hold not_mounted "${mp#"$MOUNT_ROOT"/}" "${mp#"$MOUNT_ROOT"/} is not mounted"; return 1; }
        FU_PRINT+="$x $mp"$'\n'
    done
    return 0
}
# WHAT IS MISSING TONIGHT is one question with two answers, and either holds the unit:
#   * lib/parts.sh (2.87): it remembers on which pools, disks and datasets the files lay at the last run - also those taken out of Unraid
#     since -, and the user's «That's intended…» counts there. Asked, never asked again here: files_part
#   * files_disks_there: every disk or pool Unraid has assigned, that is not mounted, was once (FL_SEEN) and that the share may use, whoever
#     remembers a file of it there. The mover can bring files to a disk nobody ever saw one on, and the next night that disk is the one that broke
# files_parts <share ...> - its notes are there, of every one of these shares. Without them (the first run after an update, a share that was set to off
# for a while) it asks settings.ini and the snapshots, and here the last state's record speaks too: its bases
files_parts() {
    local s
    [[ "${PM_STATE:-none}" == "ours" ]] || return 1
    for s in "$@"; do [[ -n "${PM_SHARE[$s]:-}" ]] || return 1; done
}
# files_part - 1: a part of the unit is missing, parts.sh says (the run has said it already, with its reason and what to do). An app or VM
# does not wait for the rest of the backup place's share, as in Kopia: its package is tonight's (or files_source misses it)
files_part() {
    local k=""
    case "$FU_KIND" in
        share)  k="${PART_SHARE[$FU_NAME]:-}" ;;
        app|vm) k="${PART_ITEM[$FU_KIND:$FU_NAME]:-}" ;;
    esac
    [[ -n "$k" ]] || return 0
    files_hold part_missing "${PART_NAME[$k]:-$k}" "a part of it is missing: ${PART_NAME[$k]:-$k}"
    FU_HELD_SAID=1
    return 1
}
# files_disks_there <share ...> - whatever the share is read from: a disk or pool that did not come up is simply not in the plan, and its
# files would be taken for deleted. The hold names all of them (with commas): each has its own yes, base:<name>, until it is mounted again
files_disks_there() {
    local away l t s miss="" are=is
    away="$(files_disks)" || { files_hold disks_unknown "" "Unraid's list of disks can't be read"; return 1; }
    while IFS='|' read -r l t; do
        [[ -n "$l" ]] && ! files_meant "base:$l" || continue
        if [[ -n "$FU_N" ]] && ! files_parts "$@" && jq -e --arg b "$l" '.bases | index([$b]) != null' <<<"$FU_NJ" >/dev/null; then miss+="${miss:+,}$l"; continue; fi
        [[ -n "${FL_SEEN[$l]+x}" ]] || continue
        for s in "$@"; do if files_disk_may "$s" "$l" "$t"; then miss+="${miss:+,}$l"; break; fi; done
    done <<<"$away"
    [[ -n "$miss" ]] || return 0
    [[ "$miss" != *,* ]] || are=are
    files_hold disk_missing "$miss" "${miss//,/, } $are not mounted, and a part of it may lie there. Bring it back (Unraid's page Main). Gone for good, or nothing of it was there? $UB_FILES_MEANT_S"
    return 1
}
# THE USER'S YES («That's intended…»), backup.sh --part-accept=<key>, taken back with --part-undo=<key>. NO YES ON RECORD, NOTHING LEFT OUT: what was
# copied and isn't there holds its unit, however it went. Two keys are ours:
#   empty:<share or share/folder>  a share, or an app's or VM's folder, that had files and is empty tonight (code empty), or is nowhere any more - deleted,
#                                  renamed, its dataset destroyed (code gone; the share when nothing of it is left, else the folder). With the yes
#                                  the empty state is made, or the one without the folder; nothing is suspicious, and the older states
#                                  age as ever. Of a share that is nowhere, or an app with nothing else, no state is made. Over once
#                                  something is in the folder again (files_meant_look, in every run; at the latest with the
#                                  first state that has files of it, files_meant_over)
#   base:<disk or pool>            assigned and not mounted: nobody waits for it. Over once it is mounted again (files_seen_look). The same click
#                                  is the yes for what lay there alone, by parts.sh's notes (files_base_only), and these end with it
#   state/meant-empty.json {v: 1, accepted: {<key>: <when>, or {at: <when>, with: <the base: key it came with>}}}
# The other yeses (ds:, sub:) are lib/parts.sh's, in parts.json, and count here too: files_away. One click, one handler (backup.sh); base: asks both
# (parts_base_accept). Two files on purpose: --seen ends a base: yes without the engine's lock while parts.json is written anew behind it
# by every run, and an engine that doesn't know these keys (1.99.4) would drop them there
UB_FILES_MEANT="$UB_STATE/meant-empty.json"
files_meant_read() {
    local p
    FL_MEANT=()
    [[ -f "$UB_FILES_MEANT" && ! -L "$UB_FILES_MEANT" ]] || return 0
    while IFS= read -r p; do [[ -z "$p" ]] || FL_MEANT[$p]=1; done \
        < <(jq -r 'select(type == "object" and .v == 1) | .accepted | objects | keys[] | select(test("^(empty|base):[^\u0000-\u001f]+$"))' "$UB_FILES_MEANT" 2>/dev/null)
    return 0
}
files_meant_note() { # files_meant_note <add|del> <key ...> - and FL_MEANT as it is then. add: what comes after a base: key came with it; del: goes with it
    local how="$1" rc; shift
    files_state_edit "$UB_FILES_MEANT" '($k[0] | if startswith("base:") then . else "" end) as $b | .v = 1 | .accepted = (reduce $k[] as $x (.accepted | if type == "object" then . else {} end;
            if $how == "add" then .[$x] //= (if $b == "" or $x == $b then $now else {at: $now, with: $b} end) else del(.[$x]) | with_entries(select(.value | type != "object" or .with != $x)) end))' \
        --arg how "$how" --argjson now "$(date +%s)" --argjson k "$(files_json_list "$@")"; rc=$?
    files_meant_read
    return "$rc"
}
files_meant() { [[ -n "${FL_MEANT[$1]:-}" ]]; }
# files_filled <share or share/folder> - something is in it, on a pool or disk that is awake (a sleeping one is never woken for this)
files_filled() {
    local b
    for b in "${!INV_BASE_PATH[@]}"; do
        ub_base_sleeps "$b" && continue
        [[ -d "${INV_BASE_PATH[$b]}/$1" ]] && ! files_empty "${INV_BASE_PATH[$b]}/$1" && return 0
    done
    return 1
}
files_meant_look() {
    local p
    local -a over=()
    files_meant_read
    for p in "${!FL_MEANT[@]}"; do
        [[ "$p" == empty:* ]] && files_filled "${p#empty:}" || continue
        log "  '${p#empty:}' has something in it again - «That's intended…» for its being empty is over"
        over+=( "$p" )
    done
    (( ${#over[@]} == 0 )) || files_meant_note del "${over[@]}" || log "  (it could not be noted)"
    return 0
}
# files_meant_over - a state with files in it was made: whatever was said about its being empty is over. files_meant_look can't see it on a disk that
# slept when the run began, and the next emptying would go by without a question
files_meant_over() {
    local p k
    local -a over=()
    if [[ "$FU_KIND" == "share" ]]; then (( FU_FILES == 0 )) || ! files_meant "empty:$FU_NAME" || over=( "empty:$FU_NAME" )
    else
        for p in "${FU_PARTS[@]}"; do
            in_list "$p" "${FU_EMPTY[@]}" && continue
            for k in "empty:$p" "empty:${p%%/*}"; do ! files_meant "$k" || in_list "$k" "${over[@]}" || over+=( "$k" ); done
        done
    fi
    (( ${#over[@]} )) || return 0
    for k in "${over[@]}"; do log "  '${k#empty:}' has files again - «That's intended…» for its being empty is over"; done
    files_meant_note del "${over[@]}" || log "  (it could not be noted)"
    return 0
}
# files_base_only <disk or pool> -> empty:<…> keys, one per line: what parts.sh's notes know there and nowhere else, of what goes to a USB disk - the
# shares, and the folders of apps and VMs in others. Asked before parts.sh forgets it (parts_accept)
files_base_only() {
    local b="$1" id k s t n rel any=""
    local -A one=()
    for id in "${TGT_IDS[@]}"; do ! target_files "$id" || any=1; done
    [[ -n "$any" ]] || return 0
    for k in "${!PM_ON[@]}"; do s="${k%$'\x1f'*}"; [[ "${k#*$'\x1f'}" == "$b" && -n "${one[$s]-x}" ]] && one[$s]=1 || one[$s]=""; done
    for s in "${!one[@]}"; do
        [[ -n "${one[$s]}" && "$(share_mode "$s")" != "off" ]] && ! files_filled "$s" || { one[$s]=""; continue; }
        printf 'empty:%s\n' "$s"
    done
    while IFS='|' read -r t n _; do
        [[ -n "$n" ]] || continue
        while IFS='|' read -r s rel; do
            [[ -n "$s" && -z "${one[$s]:-}" && "${PM_PATH[$s/$rel]:-}" == "$b"$'\n' ]] && ! files_filled "$s/$rel" && printf 'empty:%s/%s\n' "$s" "$rel"
        done < <(kopia_item_parts "$t" "$n" -)
    done < <(kopia_items)
    return 0
}
# files_meant_say <accept|undo> <key> - the click (behind the engine's lock, after inv_scan and parts_look): one line of JSON, as parts_accept. Only for what
# is so now: a share or folder the last run that reached it held because it was empty or gone, and that still is; a disk or pool that is assigned and not
# mounted, or that parts.sh misses, with something that lay there alone
files_meant_say() {
    local how="$1" key="$2" p="${2#*:}" f ok="" x
    local -a keys=( "$2" ) with=()
    files_meant_read
    if [[ "$how" == "undo" ]]; then ! files_meant "$key" || ok=1
    elif [[ "$key" == base:* ]]; then
        mapfile -t with < <(files_base_only "$p")
        x=$'\n'"$(files_disks)"$'\n'; [[ "$x" != *$'\n'"$p|"* ]] || ok=1
        if [[ -z "$ok" ]] && (( ${#with[@]} )) && in_list "$key" "${PART_LIST[@]}"; then
            ok=1; [[ -z "${INV_BASE_PATH[$p]:-}" ]] || keys=()           # another one under its name is mounted: nobody waits for that one, but for what lay on the old one
        fi
        keys+=( "${with[@]}" )
    else
        for f in "$UB_STATE"/target-*/states.json; do
            [[ -f "$f" && ! -L "$f" ]] && jq -e --arg p "$p" 'any(.units[]?; .dir != "Flash" and .last.result == "held" and (.last.code == "empty" or .last.code == "gone") and .last.value == $p)' "$f" >/dev/null 2>&1 && ok=1
        done
        [[ -z "$ok" ]] || ! files_filled "$p" || ok=""
    fi
    [[ -n "$ok" ]] || { jq -nc '{ok: false, why: "not_missing"}'; return 0; }
    if files_meant_note "$([[ "$how" == "undo" ]] && echo del || echo add)" "${keys[@]}"; then jq -nc --arg k "$key" --arg p "$p" '{ok: true, key: $k, name: $p}'; else jq -nc '{ok: false, why: "write"}'; fi
    return 0
}
UB_FILES_MEANT_S="Say so on Mr. Backupsy's page («That's intended…»)"
UB_FILES_MEANT_T="Emptied on purpose? $UB_FILES_MEANT_S"
UB_FILES_GONE_T="Renamed, or no longer used? Set that right in Mr. Backupsy's setup. Deleted on purpose? $UB_FILES_MEANT_S"
files_empty() { [[ -z "$(find "$1" -mindepth 1 -maxdepth 1 -print -quit 2>/dev/null)" ]]; }

# files_source - the unit's sources put together -> FL_LAYERS, FU_PARTS (an app's or VM's folders and its package, relative), FU_EMPTY,
# FU_LIVE, FU_BASES, FU_SHARES, FU_PRINT; 1 = held, nothing on the disk was touched.
# A share: its mount; one subfolder per base («split») becomes one LAYER per base - on the disk it is one share again. An app or a
# VM: layer k = <share>/<path> from the k-th base that has it, read-only binds in the private staging area, its package of tonight
# among them. One rsync for all layers, never one after the other: each --delete would remove the others' files
# files_away <share> <folder in it> [pool or disk] - the user said that what belongs there stays away («That's intended…»): a dataset that isn't mounted
# (parts.sh PART_OK) or a btrfs subvolume no snapshot can hold (sub:, common.sh unheld_ok) - it, or one it lies in
files_away() {
    local k s b r x id u
    for k in "${!PART_OK[@]}"; do
        while IFS=$'\x1f' read -r s b r; do
            [[ "$s" == "$1" && ( -z "${3:-}" || "$b" == "$3" ) && ( -z "$r" || "$2" == "$r" || "$2" == "$r/"* ) ]] && return 0
        done <<<"${PART_IN[$k]:-}"
    done
    for x in "${UNHELD[@]}"; do
        IFS=$'\x1f' read -r _ b s r _ id u <<<"$x"
        [[ "$s" == "$1" && ( -z "${3:-}" || "$b" == "$3" ) && ( "$2" == "$r" || "$2" == "$r/"* ) ]] && unheld_ok "$b" "$id" "$u" && return 0
    done
    return 1
}
# files_nowhere <share> - nothing of it is on any pool or disk (deleted, renamed, its dataset destroyed or left out), and the plan doesn't have it
files_nowhere() { local l="${INV_LOCS[$1]:-}"; [[ -z "${l//[[:space:]]/}${SHARE_MOUNTED[$1]:-}" ]] && ! in_list "$1" "${PLAN_MOUNT[@]}"; }
# files_gone_from <share> [folder] - that share, or the folder in it, is nowhere: 0 when the user said so (FO), else held. The share when nothing of it is
# left, else the folder: one yes for all that lay in the share
files_gone_from() {
    local p="$1${2:+/$2}" mp void=1
    files_disks_there "$1" || return 1                     # it may lie on one that isn't mounted (a yes taken back too)
    while IFS= read -r mp; do [[ -z "$mp" ]] || files_empty "$mp" || void=""; done < <(share_mount_points "$1")
    if files_meant "empty:$p" || { [[ -n "$void" ]] && files_meant "empty:$1"; }; then FO="it is gone - you said that's intended"; return 0; fi
    if files_nowhere "$1"; then files_hold gone "$1" "${2:+$p is not there: }the share '$1' is nowhere any more. $UB_FILES_GONE_T"
    else files_hold gone "$p" "$p is nowhere any more. $UB_FILES_GONE_T"; fi
}
# files_had <share/folder> - what the newest state has of it: no | empty | full
files_had() { jq -r --arg p "$1" 'if (.parts // [] | index([$p])) == null then "no" elif (.empty // [] | index([$p])) == null then "full" else "empty" end' <<<"${FU_NJ:-null}"; }
# files_out <share> <folder> - a folder of the app or VM at work that the user left out, with nothing at its place tonight: FO says why. Something lies there
# (Docker started the app anew, say): that is the folder now. Nobody's word: held, here or in files_source
files_out() {
    local mp there="" full=""
    FO=""
    [[ -n "${SHARE_MOUNTED[$1]:-}" ]] || ! in_list "$1" "${PLAN_MOUNT[@]}" || return 1        # it should be mounted and isn't: nobody knows what lies there (files_mounted holds)
    while IFS= read -r mp; do
        [[ -n "$mp" && -d "$mp/$2" && ! -L "$mp/$2" ]] || continue
        there=1; files_empty "$mp/$2" || full=1
    done < <(share_mount_points "$1")
    [[ -z "$full" ]] || return 1
    if files_away "$1" "$2"; then FO="you said that's intended"
    elif [[ "$FU_KIND" == "vm" && "$(vm_mode "$FU_NAME")" == "off" ]]; then FO="the VM is left out of the backup"
    elif [[ -z "${SHARE_MOUNTED[$1]:-}" && "$(share_mode "$1")" == "off" ]] && ! in_list "$1" "${PLAN_MOUNT[@]}"; then FO="the share '$1' is left out of the backup"
    elif [[ -z "$there" ]] && { [[ -n "${SHARE_MOUNTED[$1]:-}" ]] || files_nowhere "$1"; }; then
        files_gone_from "$1" "$2" || return 1
        [[ "$(files_had "$1/$2")" != "full" ]] || FU_MEANT=1
    fi
    [[ -n "$FO" ]]
}
files_source() {
    local s b k mp line rel sh pf x n_had src got full role dst l only="" away=""
    local -a parts=() out=()
    FL_LAYERS=(); FU_PARTS=(); FU_EMPTY=(); FU_LIVE=(); FU_OFF=(); FU_SHARES=(); FU_PRINT=""; FU_PKG=""; FU_MEANT=""
    case "$FU_KIND" in
        flash)
            mp="$MOUNT_ROOT/$FLASH_SOURCE_NAME"
            [[ "$PLAN_FLASH" == "snapshot" ]] && mountpoint -q "$mp" 2>/dev/null || { files_hold not_mounted flash "the flash's snapshot is not mounted"; return 1; }
            FU_PRINT="$(stat -c '%d:%i' -- "$mp") $mp"$'\n'; FL_LAYERS=( "$mp/" ); FU_BASES=""
            files_empty "$mp" && { files_hold empty flash "the flash's snapshot is empty"; return 1; }
            return 0 ;;
        share)
            FU_SHARES=( "$FU_NAME" )
            if files_nowhere "$FU_NAME"; then
                if files_away "$FU_NAME" ""; then FO="you said that's intended"; else files_gone_from "$FU_NAME" || return 1; fi
                FU_LEFT="$FU_NAME"; FU_LEFT_T="$FO"
                return 1
            fi
            files_mounted "$FU_NAME" && files_disks_there "$FU_NAME" || return 1
            full=""
            while IFS= read -r mp; do
                [[ -n "$mp" ]] || continue
                FL_LAYERS+=( "$mp/" ); files_empty "$mp" || full=1
            done < <(share_mount_points "$FU_NAME")
            (( ${#FL_LAYERS[@]} )) || { files_hold not_mounted "$FU_NAME" "the share '$FU_NAME' is not mounted"; return 1; }
            if [[ -z "$full" && -n "$FU_N" ]] && (( $(jq -r .files <<<"$FU_NJ") > 0 )); then
                files_meant "empty:$FU_NAME" || { files_hold empty "$FU_NAME" "the share '$FU_NAME' is empty tonight and was not before. $UB_FILES_MEANT_T"; return 1; }
                FU_MEANT=1; log "  (it is empty - you said that's intended)"
            fi
            [[ "${SHARE_MOUNTED[$FU_NAME]}" == "live" ]] && FU_LIVE=( "$FU_NAME" )
            FU_BASES="$(share_bases "$FU_NAME")"
            return 0 ;;
    esac
    # its package: tonight's, else the one the place still has (an app without a container tonight)
    pf="$(item_pkg "$FU_KIND" "$FU_NAME")"; [[ "$pf" == "-" ]] && pf="$(pkg_folder "$FU_NAME")"
    while IFS='|' read -r sh rel; do
        [[ -n "$sh" ]] || continue
        if files_out "$sh" "$rel"; then out+=( "$sh/$rel ($FO)" ); FU_LEFT="${FU_LEFT:-$sh/$rel}"
        elif [[ -n "$FU_HELD" ]]; then FU_LEFT=""; return 1
        else parts+=( "folder|$sh|$rel" ); fi
    done < <(kopia_item_parts "$FU_KIND" "$FU_NAME" -)
    if (( ${#parts[@]} == 0 && ${#out[@]} > 0 )); then
        # only its package would be left, and that is in the backup place: a state like that would look whole and push the whole ones out
        FU_LEFT_T="without ${out[0]} only its package is left"
        return 1
    fi
    FU_LEFT=""
    # 2.97: settings.ini names no folder of it (an app that keeps nothing on the server, a VM without a disk in a share): its package is all there
    # is of it, and a state of that is whole - as in Kopia. One that is named and can't be used is something else
    if (( ${#parts[@]} == 0 )); then
        only=1
        [[ -z "$(cfg_list "$FU_KIND|$FU_NAME|folder")" ]] || { files_hold no_parts "" "settings.ini names no folder of it that can be used"; return 1; }
    fi
    for x in "${out[@]}"; do log "  (without $x)"; done
    [[ -n "${DUMPS_SHARE:-}" ]] && parts+=( "pkg|$DUMPS_SHARE|$(dumps_rel)/${FU_KIND}s/$pf" )
    for line in "${parts[@]}"; do IFS='|' read -r _ sh _ <<<"$line"; in_list "$sh" "${FU_SHARES[@]}" || FU_SHARES+=( "$sh" ); done
    files_mounted "${FU_SHARES[@]}" && files_disks_there "${FU_SHARES[@]}" || return 1
    for line in "${parts[@]}"; do
        IFS='|' read -r role sh rel <<<"$line"
        n_had="$(files_had "$sh/$rel")"
        got=""; full=""; k=0
        while IFS= read -r mp; do
            [[ -n "$mp" ]] || continue
            src="$mp/$rel"
            if [[ -d "$src" && ! -L "$src" ]]; then
                got=1; files_empty "$src" || full=1
                dst="$UB_STAGE/files/l$k/$sh/$rel"
                for l in "${FU_PARTS[@]}"; do [[ "$sh/$rel" == "$l/"* ]] && dst=""; done       # a folder of it already lies in another of its folders
                if [[ -n "$dst" ]]; then
                    files_bind "$src" "$dst" "$mp" "$UB_STAGE/files/l$k/$sh" "$rel" || { files_hold not_mounted "$sh/$rel" "$sh/$rel could not be bound"; return 1; }
                    in_list "$UB_STAGE/files/l$k/" "${FL_LAYERS[@]}" || FL_LAYERS+=( "$UB_STAGE/files/l$k/" )
                fi
            fi
            k=$((k+1))
        done < <(share_mount_points "$sh")
        if [[ -z "$got" ]]; then
            [[ "$role" == "pkg" && "$n_had" == "no" ]] && continue            # it never had one (its container is gone): its folders alone
            files_gone_from "$sh" "$rel" || return 1
            log "  (without $sh/$rel ($FO))"
            [[ "$n_had" != "full" ]] || FU_MEANT=1
            away="$sh/$rel"
            continue
        fi
        if [[ -z "$full" ]]; then
            if [[ "$n_had" == "full" ]]; then
                files_meant "empty:$sh/$rel" || { files_hold empty "$sh/$rel" "$sh/$rel is empty tonight and was not before. $UB_FILES_MEANT_T"; return 1; }
                FU_MEANT=1; log "  ($sh/$rel is empty - you said that's intended)"; away="$sh/$rel"
            fi
            FU_EMPTY+=( "$sh/$rel" )
        fi
        FU_PARTS+=( "$sh/$rel" ); [[ "$role" == "pkg" ]] && FU_PKG="$sh/$rel"
        [[ "${SHARE_MOUNTED[$sh]}" == "live" && "$role" == "folder" ]] && FU_LIVE+=( "$sh/$rel" )
    done
    # no package either (2.97): nothing to make a state of - held, or left alone when the user said so
    if (( ${#FU_PARTS[@]} == 0 )) || [[ -n "$only" && "${#FU_EMPTY[@]}" -gt 0 ]]; then
        [[ -n "$away" ]] || { files_hold no_parts "" "it has neither a folder nor a package"; return 1; }
        FU_LEFT="$away"; FU_LEFT_T="you said that's intended"
        return 1
    fi
    # a VM that is off has nobody writing to its disks: read live all the same, but not torn - as long as it stays off (files_vm_stayed)
    FU_OFF_AT="$(date +%s)"
    if [[ "$FU_KIND" == "vm" ]] && (( ${#FU_LIVE[@]} )) && files_vm_off; then FU_OFF=( "${FU_LIVE[@]}" ); FU_LIVE=(); fi
    FU_BASES="$(for s in "${FU_SHARES[@]}"; do share_bases "$s"; done | awk '!seen[$0]++')"
    mapfile -t FL_LAYERS < <(printf '%s\n' "${FL_LAYERS[@]}" | LC_ALL=C sort -V)
    return 0
}
# files_vm_stayed - still off, and nothing in its folders was changed since it was asked first (started and off again in between)
files_vm_stayed() {
    local p mp x
    files_vm_off || return 1
    for p in "${FU_OFF[@]}"; do
        while IFS= read -r mp; do
            [[ -n "$mp" && -d "$mp/${p#*/}" ]] || continue
            x="$(find "$mp/${p#*/}" -type f -newerct "@$FU_OFF_AT" -print -quit 2>/dev/null)" && [[ -z "$x" ]] || return 1
        done < <(share_mount_points "${p%%/*}")
    done
    return 0
}
files_vm_off() { local st; st="$(LC_ALL=C timeout -k 2 20 virsh domstate "$FU_NAME" 2>/dev/null | head -n 1)"; [[ "$st" == "shut off" ]]; }
# files_bind <source> <target> <the share's mount> <the share in the layer> <path below it> - with whatever is mounted below it (child
# datasets), the folders above it with their owner and mode
files_bind() {
    local src="$1" dst="$2" from="$3" to="$4" rel="$5" mp p
    mkdir -p "$dst" || return 1
    chown --reference="$from" -- "$to" 2>/dev/null; chmod --reference="$from" -- "$to" 2>/dev/null
    p="${rel%/*}"
    while [[ "$p" != "$rel" && -n "$p" ]]; do
        mountpoint -q "$to/$p" 2>/dev/null || { chown --reference="$from/$p" -- "$to/$p" 2>/dev/null; chmod --reference="$from/$p" -- "$to/$p" 2>/dev/null; }
        [[ "$p" == */* ]] || break
        p="${p%/*}"
    done
    ro_bind "$src" "$dst" || return 1
    while IFS= read -r mp; do
        [[ -n "$mp" ]] || continue
        ro_bind "$mp" "$dst/${mp#"$src"/}" || return 1
    done < <(mounts_below "$src" | awk '{ print length($0) "\t" $0 }' | sort -n | cut -f2-)
    return 0
}
# WHAT ONE DISK HIDES OF ANOTHER. A unit on several disks or pools is ONE rsync over its layers (one per base, in the share's order);
# where two have the same name, the first layer's wins - as /mnt/user and the overlay show it. Only a folder against a file (or
# a link) does it differently: rsync keeps the folder, whatever the order, and the file is missing without a word (seen with
# 3.5.2). So such a folder of a later layer is left out by a rule of its own (`- /<path>/`: folders only), the file of the first
# layer is copied, and the folder is named: in the state's record (hidden) and in a warning. The look reads folders only (find
# -type d: no file is asked for), and per folder the layers before it
UB_FILES_HIDDEN_MAX="${UB_FILES_HIDDEN_MAX:-1000}"        # more such folders: something else is wrong - no new state
# _fl_hidden <layer ...> -> the folders of a later layer behind a file of an earlier one, NUL after each (relative to the layers)
_fl_hidden() {
    local k j rel x
    for (( k = 2; k <= $#; k++ )); do
        while IFS= read -r -d '' rel; do
            for (( j = 1; j < k; j++ )); do
                x="${!j}$rel"
                if [[ -L "$x" ]] || { [[ -e "$x" ]] && [[ ! -d "$x" ]]; }; then printf '%s\0' "$rel"; break; fi
                [[ ! -d "$x" ]] || break
            done
        done < <(cd -- "${!k}" && find . -mindepth 1 \( -type d -name .zfs -prune \) -o -type d -printf '%P\0')
    done
}
# files_hidden - FU_HIDDEN, and a rule for each into the unit's rules; 1: not to be told (files_why says why)
files_hidden() {
    local x p
    local -A seen=()
    FU_HIDDEN=()
    (( ${#FL_LAYERS[@]} > 1 )) || return 0
    files_job "looking at $FU_KEY" _fl_hidden "${FL_LAYERS[@]}" || { files_failed hidden "" "what one of its disks hides of another could not be looked at"; return 1; }
    while IFS= read -r -d '' x; do
        p="$x"; while [[ "$p" == */* && -z "${seen[$p]:-}" ]]; do p="${p%/*}"; done
        [[ -n "${seen[$p]:-}" || -n "${seen[$x]:-}" ]] && continue          # below one of them: it goes with it
        seen[$x]=1; FU_HIDDEN+=( "$x" )
    done < <(LC_ALL=C sort -z "$FL_TMP/out")
    (( ${#FU_HIDDEN[@]} <= UB_FILES_HIDDEN_MAX )) || { files_esc "${FU_HIDDEN[0]}"; files_why hidden_many "${#FU_HIDDEN[@]}" "${#FU_HIDDEN[@]} folders lie behind a file of the same name on another disk or pool, $FE among them"; return 1; }
    for x in "${FU_HIDDEN[@]}"; do printf -- '- /%s/\0' "$(files_lit "$x")" >>"$FL_TMP/rules"; done
    for x in "${FU_HIDDEN[@]}"; do files_esc "$x"; log "  ('$FE' is a folder on a later disk or pool, a file on an earlier one: the file is copied, the folder is not)"; done
    return 0
}
# files_source_again - right before the commit: the same mounts, the same disks, every folder still there
files_source_again() {
    local was="$FU_PRINT" p sh rel mp ok x l
    if [[ "$FU_KIND" == "flash" ]]; then
        mp="$MOUNT_ROOT/$FLASH_SOURCE_NAME"; mountpoint -q "$mp" 2>/dev/null && x="$(stat -c '%d:%i' -- "$mp" 2>/dev/null)"
        [[ "${x:-} $mp"$'\n' == "$was" ]] || { files_hold source_changed flash "the flash's snapshot was unmounted while it was copied"; return 1; }
        return 0
    fi
    files_mounted "${FU_SHARES[@]}" && files_disks_there "${FU_SHARES[@]}" || return 1
    [[ "$FU_PRINT" == "$was" ]] || { files_hold source_changed "" "what it is read from was mounted anew while it was copied"; return 1; }
    for p in "${FU_PARTS[@]}"; do
        sh="${p%%/*}"; rel="${p#*/}"; ok=""
        while IFS= read -r mp; do
            [[ -n "$mp" && -d "$mp/$rel" ]] || continue
            if in_list "$p" "${FU_EMPTY[@]}" || ! files_empty "$mp/$rel"; then ok=1; fi
        done < <(share_mount_points "$sh")
        [[ -n "$ok" ]] || { files_hold part_missing "$p" "$p went away while it was copied"; return 1; }
    done
    for l in "${FL_LAYERS[@]}"; do [[ -d "$l" ]] || { files_hold source_changed "" "what it is read from was unmounted while it was copied"; return 1; }; done
    if (( ${#FU_OFF[@]} )) && ! files_vm_stayed; then FU_LIVE=( "${FU_OFF[@]}" ); FU_OFF=(); fi
    [[ "$FU_KIND" != "share" || "${#FL_LAYERS[@]}" -eq 0 ]] && return 0
    for l in "${FL_LAYERS[@]}"; do files_empty "$l" || return 0; done
    [[ -z "$FU_N" || -n "$FU_MEANT" ]] || (( $(jq -r .files <<<"$FU_NJ") == 0 )) || { files_hold empty "$FU_NAME" "the share '$FU_NAME' was empty after the copy"; return 1; }
    return 0
}

# --- One unit: cloned or continued, copied, judged, committed -------------------------------------------------------------
# _fl_rsync <rsync's arguments> - its errors thinned on their way: a dead source names a million files. «@end <lines> <vanished>» says that
# the list is whole; names that vanished are kept apart from everything else
_fl_rsync() {
    local rc
    { LC_ALL=C rsync "$@" 2>&1 >&3 3>&- | LC_ALL=C awk '
          /^$/ { next }
          /^(file|directory) has vanished: / { v++; if (v <= 1000) print; next }
          { n++; if (n <= 4000) print }
          END { printf "@end %d %d\n", n, v }' >&2; rc="${PIPESTATUS[0]}"; } 3>&1
    return "$rc"
}
# _fl_touch_back <folder> <since> - whatever was written there since gets the time no file has: rsync compares its content
_fl_touch_back() { find "$1" -type f -newerct "@$2" -print0 | xargs -0r touch -c -m -d "$UB_FILES_ODD" --; }
# _fl_doubt <state> <its clone> <since> - the same for a state in doubt, in its CLONE: the state is only read
_fl_doubt() { ( cd "$1" && find . -type f -newerct "@$3" -print0 ) | ( cd "$2" && xargs -0r touch -c -m -d "$UB_FILES_ODD" -- ); }
# _fl_links_apart <.uso> - every name in .uso/neu a file of its own: reflink copies of all that share one, made beside and put in
# their place (cut off in between: weg-lk goes with the next run, what is still linked is found again)
_fl_links_apart() {
    local D="$1" x
    [[ ! -L "$D/weg-lk" ]] && rm -rf --one-file-system -- "$D/weg-lk" && mkdir -- "$D/weg-lk" && cd "$D/neu" || return 1
    find . -type f -links +1 -print0 | xargs -0r cp -a --no-preserve=links --reflink=always --parents -t "$D/weg-lk" -- || return 1
    _fl_alive || return 1
    cp -rl --remove-destination -- "$D/weg-lk/." "$D/neu/" && rm -rf --one-file-system -- "$D/weg-lk" || return 1
    x="$(find . -type f -links +1 -print -quit)" && [[ -z "$x" ]]
}
# _fl_verify <neu> <layer ...> - every file with the time no file has, read and compared with the server's (the first layer that has it): the
# same bytes - it gets that one's time, taken BEFORE it was read (a live share: changed meanwhile, it is copied); anything else stays as it is
_fl_verify() {
    local neu="$1" rel l s
    shift
    cd -- "$neu" || return 1
    while IFS= read -r -d '' rel; do
        _fl_alive || return 1
        for l in "$@"; do
            [[ -e "$l$rel" || -L "$l$rel" ]] || continue
            if [[ -f "$l$rel" && ! -L "$l$rel" ]] && s="$(stat -c '%.9Y' -- "$l$rel" 2>/dev/null)" && cmp -s -- "$l$rel" "./$rel"; then
                touch -c -m -d "@$s" -- "./$rel" || return 1
            fi
            break
        done
    done < <(find . -type f -newermt "$UB_FILES_ODD_BEFORE" ! -newermt "$UB_FILES_ODD" -printf '%P\0')
    return 0
}
# files_verify - as a part of the copy (FL_PHASE copy: checkpoints are made, what was compared counts from then on)
files_verify() { files_job "comparing $FU_KEY" _fl_verify "$FL_NEU" "${FL_LAYERS[@]}" || { files_failed compare "" "what an earlier run wrote could not be compared"; return 1; }; }
# _fl_teil <.uso> [make] - the folder of the file being written: whatever lies in it goes
_fl_teil() {
    [[ -d "$1" && ! -L "$1" && ! -L "$1/weg-teil" ]] && _fl_alive || return 1
    [[ ! -d "$1/weg-teil" ]] || rm -rf --one-file-system -- "$1/weg-teil" || return 1
    [[ -z "${2:-}" ]] || mkdir -m 0700 -- "$1/weg-teil"
}
# files_vm_full - a VM's state never builds on another one
files_vm_full() { [[ "$FU_KIND" == "vm" ]]; }
_fl_odd_left() { find "$1" -type f -newermt "$UB_FILES_ODD_BEFORE" ! -newermt "$UB_FILES_ODD" -print -quit; }

files_why() { # files_why <code> <value> <text> - why the unit has no new state (its first reason stays)
    [[ -n "$FU_FAIL" ]] || { FU_FAIL="$1"; FU_FAIL_V="$2"; FU_FAIL_T="$3"; }
    return 1
}
# files_failed <what went wrong, when it isn't the disk> - after a step on the disk said no
files_failed() {
    case "$FL_GIVE" in
        yanked)  files_why yanked "" "the disk is gone" ;;
        full)    files_why full "" "the disk is full" ;;
        sync)    files_why sync "" "the disk did not keep what was written to it" ;;
        stuck)   files_why stuck "" "the disk does not answer" ;;
        changed) files_why changed "" "the disk's mount or its marker is no longer what it was" ;;
        *)       files_why "$1" "${2:-}" "${3:-$1}" ;;
    esac
}
files_neu_put() { files_neu_json "$FL_TMP/neu.json" "${1:-}" && files_write _fl_put "$FL_TMP/neu.json" "$FL_NEU.json"; }
# files_size_from <state, "" or neu> -> FU_BYTES_FROM: how much would be copied with this state as the base ("": all of it; neu: into the copy as it is now), a changed file
# as a whole. A state is only ever rsync's --compare-dest (read), the target an empty folder in RAM and nothing written there either. Never with rsync's -H then: with it
# and --compare-dest rsync 3.5.1 waits for ever once a file the state has got a second name (ln one two; review F6c). So a file with several names counts once per name:
# what is needed at most. Holes don't count: _holes takes them off, and only then are they looked for (files_fits). $FL_TMP/items keeps what would be copied
files_size_from() {
    local rc to="$FL_TMP/empty/"
    local -a with=()
    mkdir -p "$FL_TMP/empty"
    case "$1" in "") ;; neu) with=( -H --delete --delete-excluded ); to="$FL_NEU/" ;; *) with=( "--compare-dest=$FU_PATH/$1" ) ;; esac
    files_job "comparing $FU_KEY" _fl_rsync_sizes -aAXn --numeric-ids --whole-file --modify-window=-1 '--filter=-xsr trusted.SGI_ACL_*' --from0 "--filter=. $FL_TMP/rules" --no-h --stats \
        '--out-format=%i %l %n' "${with[@]}" "${FL_LAYERS[@]}" "$to"; rc=$?
    (( rc == 0 || rc == 23 || rc == 24 )) || return 1
    FU_BYTES_FROM="$(sed -n 's/^Total transferred file size: \([0-9]*\) bytes.*/\1/p' "$FL_TMP/out")"
    mv -f -- "$FL_TMP/out" "$FL_TMP/items"
    is_uint "$FU_BYTES_FROM"
}
# _fl_rsync_sizes - _fl_rsync with --out-format='%i %l %n': of its items the files of 1 MiB and more, those that replace one, and one line for all that is deleted
_fl_rsync_sizes() {
    local rc
    _fl_rsync "$@" | LC_ALL=C awk '/^\*deleting / { if (!d++) print "@deletes"; next } /^[<>ch.*][fdLDS][^ ]{9} / { if (substr($0, 1, 2) == ">f" && ($2 >= 1048576 || substr($0, 3, 1) != "+")) print; next } { print }'
    rc="${PIPESTATUS[0]}"
    return "$rc"
}
# _fl_holes <list, NUL> <layer ...> - the bytes of these files that are holes on the server: the copy leaves them out as well
_fl_holes() {
    local list="$1" rel l z b bs sum=0 h
    shift
    while IFS= read -r -d '' rel; do
        for l in "$@"; do
            [[ -e "$l$rel" || -L "$l$rel" ]] || continue
            [[ -f "$l$rel" && ! -L "$l$rel" ]] && read -r z b bs <<<"$(stat -c '%s %b %B' -- "$l$rel" 2>/dev/null)" && [[ "$z" =~ ^[0-9]+$ ]] || break
            h="$(xfs_io -r -c 'seek -a -r 0' -- "$l$rel" 2>/dev/null | awk -v z="$z" '$1 == "HOLE" { if (h == "") h = $2; ok = 1 } $1 == "DATA" { if (h != "" && $2 != "EOF") { s += $2 - h; h = "" } ok = 1 }
                END { if (h != "" && h < z) s += z - h; if (ok) printf "%.0f", s }')"
            # it can't say where they are: the blocks the file takes there
            [[ "$h" =~ ^[0-9]+$ ]] || h=$(( b * bs < z ? z - b * bs : 0 ))
            sum=$(( sum + h ))
            break
        done
    done <"$list"
    printf '%s\n' "$sum"
}
# files_holes_off - FU_BYTES_FROM without the holes of the 5000 largest files files_size_from just found
files_holes_off() {
    local x
    : >"$FL_TMP/hl"
    while IFS= read -r x; do files_unesc "$x"; printf '%s\0' "$FE" >>"$FL_TMP/hl"; done < <(grep -a '^>f' "$FL_TMP/items" | awk '$2 >= 1048576' | LC_ALL=C sort -t ' ' -k2,2nr | sed -n '1,5000p' | cut -d ' ' -f 3-)
    [[ -s "$FL_TMP/hl" ]] || return 0
    files_job "measuring $FU_KEY" _fl_holes "$FL_TMP/hl" "${FL_LAYERS[@]}" || return 1
    x="$(head -n 1 "$FL_TMP/out")"
    is_uint "$x" && (( x <= FU_BYTES_FROM )) && FU_BYTES_FROM=$(( FU_BYTES_FROM - x ))
    return 0
}
files_need_from() { files_size_from "$1" && files_holes_off; }
# _fl_unlink <neu> <list, NUL> - files of an unfinished copy that are copied again: gone first, the room is needed
_fl_unlink() { _fl_alive && cd -- "$1" && xargs -0r rm -f -- <"$2"; }
# files_fits - before anything of the unit is copied: has it the room? 1: it does not fit (FL_GIVE full: files_no_room says it, its older states stay),
# or the disk gave up. What a file takes counts whole, nothing is taken off for what the copy frees on its way: only where all of .uso/neu is this copy's own (a VM, a first
# copy that goes on) files that are copied again go first. A copy that goes on and frees something else as well is not judged here: the look at the room while
# it runs (files_job) is
files_fits() {
    local on="$1" x
    files_free || { files_failed room "" "its room could not be asked"; return 1; }
    [[ -z "$on" || -z "$FU_BASE" ]] || return 0
    files_size_from neu || { [[ -z "$FL_GIVE" ]] || { files_failed; return 1; }; return 0; }
    if [[ -n "$on" ]]; then
        : >"$FL_TMP/again"
        while IFS= read -r x; do files_unesc "$x"; printf '%s\0' "$FE" >>"$FL_TMP/again"; done < <(grep -a '^>f[^+]' "$FL_TMP/items" | cut -d ' ' -f 3-)
        if [[ -s "$FL_TMP/again" ]]; then
            files_write _fl_unlink "$FL_NEU" "$FL_TMP/again" || { files_failed drop "" "what is copied again could not be put away"; return 1; }
            files_sync || { files_failed sync; return 1; }
            files_free || { files_failed room "" "its room could not be asked"; return 1; }
        fi
    fi
    (( FU_BYTES_FROM + UB_FILES_ROOM > FL_AVAIL )) || return 0
    files_holes_off || { [[ -z "$FL_GIVE" ]] || { files_failed; return 1; }; return 0; }
    (( FU_BYTES_FROM + UB_FILES_ROOM > FL_AVAIL )) || return 0
    ! grep -qax '@deletes' "$FL_TMP/items" || [[ -z "$on" ]] || return 0
    log "  (it needs $(human "$FU_BYTES_FROM"), $(human "$FL_AVAIL") are free - not begun)"
    FL_GIVE="full"; files_failed
    return 1
}
# files_clone - .uso/neu made from the base (none: empty): «phase clone» first - cut off there it is dropped, not continued
files_clone() {
    local good a since
    FU_TRIES=1; FU_STARTED="$(date +%s)"; FL_COPY="$FU_STARTED"; FL_CHECK="$FU_STARTED"; FU_BASE="$FU_N"; FU_COMPARE=""
    ! files_vm_full || FU_BASE=""
    good="$(jq -r '.good // ""' <<<"$FU_U")"
    if [[ -n "$FU_BASE" && -n "$good" && "$good" != "$FU_N" ]]; then
        # an open suspicion: is the source still as small as the newest state, or back as it was? The nearer state is the base
        if files_size_from "$FU_N"; then
            a="$FU_BYTES_FROM"
            if files_size_from "$good" && (( FU_BYTES_FROM < a )); then FU_BASE="$good"; log_file "  ($FU_KEY: nearer to the state $good than to the newest - cloned from that one)"; fi
        fi
        [[ -z "$FL_GIVE" ]] || { files_failed; return 1; }
    fi
    FL_PHASE="clone"
    if [[ "$FU_DIR" == "Flash" ]]; then files_write _fl_dir "$FL_ROOT" "$FU_PATH" "$FU_PATH/.uso"
    else files_write _fl_dir "$FL_ROOT" "$FL_ROOT/${FU_DIR%%/*}" "$FU_PATH" "$FU_PATH/.uso"; fi \
        || { files_room_gone; files_failed folder "" "its folder on the disk could not be made"; return 1; }
    files_neu_put || { files_room_gone; files_failed record "" "its record on the disk could not be written"; return 1; }
    if [[ -z "$FU_BASE" ]]; then
        files_write _fl_dir "$FL_NEU" || { files_failed folder "" "its folder on the disk could not be made"; return 1; }
    else
        if ! files_job "cloning $FU_KEY" cp -a --no-preserve=links --reflink=always -T -- "$FU_PATH/$FU_BASE" "$FL_NEU"; then
            log_file "  (cp: $(head -n 3 "$FL_TMP/err" | cut -c1-300 | tr '\n' ' '))"
            grep -q 'No space left on device' "$FL_TMP/err" && FL_GIVE="full"
            files_failed clone "$FU_BASE" "the state $FU_BASE could not be cloned ($(head -n 1 "$FL_TMP/err" | cut -c1-200))"; return 1
        fi
        if [[ "$(jq -r --arg s "$FU_BASE" '.states[] | select(.state == $s) | .doubt' <<<"$FU_U")" == "true" ]]; then
            since=$(( $(jq -r --arg s "$FU_BASE" '.states[] | select(.state == $s) | .copy_from' <<<"$FU_U") - 2 ))
            if jq -e --arg s "$FU_BASE" --argjson t "$FL_TRUSTED" '.states[] | select(.state == $s) | .run as $r | any($t[]; . == $r)' <<<"$FU_U" >/dev/null 2>&1; then
                log "  (the state $FU_BASE is not known to this server's notes - what it wrote is compared; the run that made it ended cleanly, as noted on the disk)"
            else
                log "  (the state $FU_BASE was made in a run that did not end cleanly - what it wrote is compared)"
            fi
            FU_COMPARE=1
            files_job "marking $FU_KEY" _fl_doubt "$FU_PATH/$FU_BASE" "$FL_NEU" "$since" || { files_failed mark "" "what is to be compared could not be marked"; return 1; }
        fi
    fi
    files_sync || { files_failed sync; return 1; }
    sleep "$UB_FILES_WAIT" 7>&- 8>&- 9>&-
    FL_COPY="$(date +%s)"; FL_CHECK="$FL_COPY"; FL_PHASE="copy"
    files_neu_put || { FL_PHASE=""; files_failed record "" "its record on the disk could not be written"; return 1; }
    # a first copy can take days: from here on the pages list the unit, unfinished
    if [[ -z "$FU_N" ]]; then
        FL_BEGUN[$FU_DIR]="$(jq -nc --arg d "$FU_DIR" --arg k "$FU_KIND" --arg n "$FU_NAME" --argjson p "$FU_PLACE" --argjson t "$FU_STARTED" \
            '{dir: $d, kind: $k, name: $n, place: $p, newest: null, confirmed: 0, unclear: [], states: [], neu: {started: $t, tries: 1}}')"
        files_states_write
    fi
    return 0
}
# _fl_links_off <neu> - (a VM) files with several names go: taken apart they would share their blocks
_fl_links_off() { _fl_alive && find "$1" -type f -links +1 -delete; }
# files_continue - a copy an earlier run began
files_continue() {
    local nj
    nj="$(jq -c .neu <<<"$FU_U")"
    FU_TRIES=$(( $(jq -r .tries <<<"$nj") + 1 )); FU_STARTED="$(jq -r .started <<<"$nj")"; FL_COPY="$(jq -r .copy_from <<<"$nj")"; FL_CHECK="$(jq -r .checkpoint <<<"$nj")"
    FU_BASE="$(jq -r --arg n "$FU_N" '.neu.base as $b | if any(.states[]; .state == $b) then $b else $n end' <<<"$FU_U")"; FU_COMPARE=1
    ! files_vm_full || FU_BASE=""
    log "  (goes on where an earlier run was cut off, try $FU_TRIES)"
    FL_PHASE="back"
    if [[ -n "$FU_DOUBT" ]]; then
        # its record stays as it is until everything is marked: it names the run in doubt, and only that brings the next run here again
        log "  (the run that wrote it did not end cleanly - all it copied is compared)"
        files_job "marking $FU_KEY" _fl_touch_back "$FL_NEU" "$(( FL_COPY - 2 ))" || { files_failed mark "" "what is to be compared could not be marked"; return 1; }
    elif [[ "$(jq -r .clean <<<"$nj")" == "true" ]]; then
        # synced and noted at its end: nothing to compare. From here on it isn't clean any more - said before the first change
        FL_CHECK="$(date +%s)"; (( FL_CHECK < FL_COPY )) && FL_COPY="$FL_CHECK"
        FL_PHASE="copy"; files_neu_put || { FL_PHASE=""; files_failed record "" "its record on the disk could not be written"; return 1; }
        FL_PHASE="back"
    else
        files_job "marking $FU_KEY" _fl_touch_back "$FL_NEU" "$(( FL_CHECK - 2 ))" || { files_failed mark "" "what is to be compared could not be marked"; return 1; }
    fi
    local -a apart=( _fl_links_apart "$FU_PATH/.uso" )
    ! files_vm_full || apart=( _fl_links_off "$FL_NEU" )
    if ! files_job "preparing $FU_KEY" "${apart[@]}"; then
        grep -q 'No space left on device' "$FL_TMP/err" && FL_GIVE="full"
        files_failed links "" "its hardlinks could not be taken apart ($(head -n 1 "$FL_TMP/err" | cut -c1-200))"; return 1
    fi
    files_sync || { files_failed sync; return 1; }
    FL_CHECK="$(date +%s)"; (( FL_CHECK < FL_COPY )) && FL_COPY="$FL_CHECK"
    FL_PHASE="copy"
    files_neu_put || { FL_PHASE=""; files_failed record "" "its record on the disk could not be written"; return 1; }
    return 0
}
files_room_gone() { [[ -n "$FL_GIVE" ]] || ! grep -q 'No space left on device' "$FL_TMP/do" 2>/dev/null || FL_GIVE="full"; return 0; }

# files_errs <file> - rsync's words (3.5.1, as seen with bad sectors under files, folders and inodes), sorted:
#   FE_FILES   what could not be read (a file, or an entry whose inode could not)
#   FE_DIRS    folders that could not be listed
#   FE_GONE    what vanished while it was read, FE_NGONE how many
#   FE_BAD     the first line that fits none of these - never taken for harmless;  FE_DISK the first error on the disk's side
#   FE_FULL    no space left
#   FE_NODEL   rsync deleted nothing from some moment on: what it could not read might still be there (--delete without --ignore-errors).
#              It says that on its normal output; looked for in both. FE_LIST: something could not be listed - then it may come
#   FE_AGAIN   a folder became a second name of a file: rsync asks for the folder's default ACL afterwards, and it is a file by then
#              (3.5.2, generator). The disk is fine, the next pass has nothing to say
files_errs() {
    local l p kind x end=""
    FE_FILES=(); FE_DIRS=(); FE_GONE=(); FE_NGONE=0; FE_BAD=""; FE_DISK=""; FE_FULL=""; FE_NODEL=""; FE_LIST=""; FE_AGAIN=""
    grep -qsxF 'IO error encountered -- skipping file deletion' "$1" "$FL_TMP/out" && FE_NODEL=1
    while IFS= read -r l || [[ -n "$l" ]]; do
        kind=""; p=""
        [[ "$l" != *'No space left on device'* ]] || FE_FULL=1
        case "$l" in
            '@end '*) read -r _ x FE_NGONE <<<"$l"; end=1; (( x <= 4000 )) || FE_BAD="${FE_BAD:-more than 4000 errors}"; continue ;;
            'rsync error: '*|'rsync warning: '*|'IO error encountered -- skipping file deletion') continue ;;
            'WARNING: '*' failed verification -- update '*' (will try again).') continue ;;
            'ERROR: '*' failed verification -- update '*'.') p="${l#ERROR: }"; p="${p% failed verification -- update *}"; files_unesc "$p"; FE_FILES[$FE]=1; continue ;;
            'file has vanished: "'*'"'|'directory has vanished: "'*'"') kind=gone; p="${l#*\"}"; p="${p%\"*}" ;;
            'rsync: [sender] '*)
                if [[ "$l" =~ ^rsync:\ \[sender\]\ (read\ errors\ mapping|send_files\ failed\ to\ open)\ \"(.*)\":\ [A-Z] ]]; then kind=file; p="${BASH_REMATCH[2]}"
                elif [[ "$l" =~ ^rsync:\ \[sender\]\ readlink_stat\(\"(.*)\"\)\ failed:\ [A-Z] ]]; then kind=file; p="${BASH_REMATCH[1]}"; FE_LIST=1
                elif [[ "$l" =~ ^rsync:\ \[sender\]\ readdir\(\"(.*)\"\):\ [A-Z] || "$l" =~ ^rsync:\ \[sender\]\ opendir\ \"(.*)\"\ failed:\ [A-Z] ]]; then kind=dir; p="${BASH_REMATCH[1]}"; FE_LIST=1; fi ;;
            'rsync: [generator] get_acl: sys_acl_get_file('*', ACL_TYPE_DEFAULT): Permission denied (13)') FE_AGAIN="${FE_AGAIN:-$l}"; continue ;;
            'rsync: ['*) FE_DISK="${FE_DISK:-$l}"; continue ;;
        esac
        [[ -n "$kind" ]] || { FE_BAD="${FE_BAD:-$l}"; continue; }
        files_unesc "$p"; x=""
        for p in "${FL_LAYERS[@]}"; do [[ "$FE" == "$p"?* ]] && { x="${FE#"$p"}"; break; }; done
        [[ -n "$x" ]] || { FE_BAD="${FE_BAD:-$l}"; continue; }
        case "$kind" in gone) FE_GONE[$x]=1 ;; file) FE_FILES[$x]=1 ;; dir) FE_DIRS[$x]=1 ;; esac
    done <"$1"
    [[ -n "$end" ]] || FE_BAD="${FE_BAD:-the list of errors is cut off}"
    # what lies in a folder that could not be listed belongs to it
    local -A keep=()
    for x in "${!FE_DIRS[@]}"; do files_below_dir "$x" || keep[$x]=1; done
    local -A files=()
    for x in "${!FE_FILES[@]}"; do [[ -n "${FE_DIRS[$x]:-}" ]] || files_below_dir "$x" || files[$x]=1; done
    FE_DIRS=(); for x in "${!keep[@]}"; do FE_DIRS[$x]=1; done
    FE_FILES=(); for x in "${!files[@]}"; do FE_FILES[$x]=1; done
    return 0
}
declare -gA FE_FILES=() FE_DIRS=() FE_GONE=() FM_FILES=() FM_DIRS=() FU_GONE=()
files_below_dir() { local p="$1"; while [[ "$p" == */* ]]; do p="${p%/*}"; [[ -n "${FE_DIRS[$p]:-}" ]] && return 0; done; return 1; }
# files_same - a share read from a snapshot, after exit 23: the same copy as a dry run, deletions included, must name exactly what was missed
# (rsync gives a file it could not read another time than the source's) - more or less, and nobody knows what is in .uso/neu
files_same() {
    local l i rel x rc ino
    local -A seen=() inos=() late=()
    local -a rs=()
    for x in "${FL_RS[@]}"; do [[ "$x" == --temp-dir=* ]] || rs+=( "$x" ); done      # that folder is gone by now, and nothing is written
    files_job "checking $FU_KEY" _fl_rsync -n --ignore-errors '--out-format=%i %n' "${rs[@]}" "${FL_LAYERS[@]}" "$FL_NEU/"; rc=$?
    (( rc == 0 || rc == 23 )) || { files_failed compare "" "what was not read could not be checked (exit $rc)"; return 1; }
    files_errs "$FL_TMP/err"
    [[ -z "$FE_BAD$FE_DISK$FE_AGAIN$FE_NODEL" && "$FE_NGONE" == 0 ]] || { files_why compare "" "what was not read could not be checked ($FE_BAD$FE_DISK$FE_AGAIN${FE_NODEL:+nothing was deleted})"; return 1; }
    for x in "${!FE_DIRS[@]}"; do [[ -n "${FM_DIRS[$x]:-}" ]] || { files_why compare "$x" "another folder than before could not be listed: $x"; return 1; }; done
    for x in "${!FM_DIRS[@]}"; do [[ -n "${FE_DIRS[$x]:-}${FU_HOLES[$x]:-}" ]] || { files_why compare "$x" "a folder could be listed this time and not before: $x"; return 1; }; done
    for x in "${!FE_FILES[@]}"; do seen[$x]=1; done
    while IFS= read -r l; do
        [[ "$l" =~ ^([.\<\>ch*][^\ ]*)\ +(.+)$ ]] || continue
        i="${BASH_REMATCH[1]}"; files_unesc "${BASH_REMATCH[2]}"; rel="${FE%/}"
        [[ "$i" != .* && ${#i} -ge 9 ]] || continue        # an attribute alone is no content; the statistics below are no items
        files_below_dir "$rel" && continue                 # in a folder that can't be listed: put back as a whole
        seen[$rel]=1
        [[ "$i" =~ ^[^*]f\.\.[tT]\.+$ ]] && late[$rel]=1
    done <"$FL_TMP/out"
    if (( ${#late[@]} )); then                             # the time alone differs: one the disk can't hold?
        files_times_kept "${!late[@]}" || { files_failed compare "" "what was not read could not be checked (times)"; return 1; }
        while IFS= read -r -d '' x; do [[ -n "${FM_FILES[$x]:-}" ]] || seen[$x]=""; done <"$FL_TMP/kept"
    fi
    for x in "${!FM_FILES[@]}"; do [[ -n "${seen[$x]:-}" ]] || { files_why compare "$x" "a file that could not be read looks whole now: $x"; return 1; }; done
    # another name of a file that could not be read (a hardlink) belongs to it
    for x in "${!FM_FILES[@]}"; do ino="$(files_src_ino "$x")"; [[ -n "$ino" ]] && inos[$ino]=1; done
    for x in "${!seen[@]}"; do
        [[ -n "${seen[$x]}" && -z "${FM_FILES[$x]:-}" ]] || continue
        ino="$(files_src_ino "$x")"
        [[ -n "$ino" && -n "${inos[$ino]:-}" ]] || { files_why compare "$x" "something else than what could not be read differs from the source: $x"; return 1; }
        FM_FILES[$x]=1
    done
    return 0
}
# files_times_kept <file ...> -> $FL_TMP/kept (NUL after each): those whose time in the source is beyond what XFS holds (1901 to 2486; ZFS and
# btrfs hold 1601 from Windows) and that have the nearest one on the disk - rsync names them as different for ever
UB_FILES_T_MIN=-2147483648; UB_FILES_T_MAX=16299260424
# _fl_times <folder> <list, NUL> - «<time> <name>», NUL after each, of those that are there
_fl_times() { cd -- "$1" && { xargs -0r stat --printf '%Y %n\0' -- <"$2" 2>/dev/null || :; }; }
files_times_kept() {
    local x l t
    local -A want=()
    : >"$FL_TMP/kept"
    printf '%s\0' "$@" >"$FL_TMP/late"
    for l in "${FL_LAYERS[@]}"; do                          # the first layer that has it wins
        while IFS= read -r -d '' x; do
            t="${x%% *}"; x="${x#* }"
            [[ "$t" =~ ^-?[0-9]{1,18}$ && -z "${want[$x]:-}" ]] || continue
            if (( t < UB_FILES_T_MIN )); then want[$x]="$UB_FILES_T_MIN"; elif (( t > UB_FILES_T_MAX )); then want[$x]="$UB_FILES_T_MAX"; else want[$x]="none"; fi
        done < <(_fl_times "$l" "$FL_TMP/late")
    done
    files_job "checking $FU_KEY" _fl_times "$FL_NEU" "$FL_TMP/late" || return 1
    while IFS= read -r -d '' x; do t="${x%% *}"; x="${x#* }"; [[ "${want[$x]:-}" != "$t" ]] || printf '%s\0' "$x"; done <"$FL_TMP/out" >"$FL_TMP/kept"
    return 0
}
# A TIME THE DISK CAN'T HOLD, night after night. XFS keeps 1901-12-13 to 2486-07-02; a file of 1601 (Windows' «no date») or of 2600
# gets the nearest time there, and rsync sees a different time every night: it reads the file on both sides again and writes it
# anew. So such a file is noted in the state's record
# (clamped: the rules it was made with, and per file its size and its times in the source) and the next clone takes it as it is:
# hidden from rsync and protected in the copy (H and P) - only while the source holds the very same file (one name, the same size,
# modification and change time, to the nanosecond: any write, chmod, chown or xattr changes the change time) and the rules are the
# same, never in a copy that goes on or is compared. Found from the night after its first copy on: rsync names it then as sent for
# its time alone (>f..t......), and the disk holds the nearest time
UB_FILES_CLAMP_MAX="${UB_FILES_CLAMP_MAX:-1000}"           # so many are noted per state (more: compared again, nothing worse)
# _fl_src_stat <list, NUL> <layer ...> -> «<links> <size> <mtime> <ctime> <name>», NUL after each: a plain file in the first layer that has the name
_fl_src_stat() {
    local list="$1" rel l s
    shift
    while IFS= read -r -d '' rel; do
        for l in "$@"; do
            [[ -e "$l$rel" || -L "$l$rel" ]] || continue
            if [[ -f "$l$rel" && ! -L "$l$rel" ]] && s="$(stat --printf '%h %s %.9Y %.9Z' -- "$l$rel" 2>/dev/null)"; then printf '%s %s\0' "$s" "$rel"; fi
            break
        done
    done <"$list"
}
# _fl_four <a line of _fl_src_stat> -> l sz mt ct p (the caller's): the name as it is, blanks at its end too
_fl_four() { l="${1%% *}"; p="${1#* }"; sz="${p%% *}"; p="${p#* }"; mt="${p%% *}"; p="${p#* }"; ct="${p%% *}"; p="${p#* }"; }
# _fl_rsync_items - _fl_rsync with --out-format='%i %l %n': of its items only those sent for their time alone, as «%i %n» and at most 20000 (a first copy names every
# file), and as «@big <name>» the files from UB_FILES_BIG on that were there before (files_big)
_fl_rsync_items() {
    local rc
    _fl_rsync "$@" | LC_ALL=C awk -v big="$UB_FILES_BIG" '/^\*deleting / { next }
        /^[<>ch.*][fdLDS][^ ]{9} / { i = substr($0, 1, 11); x = substr($0, 13); z = x; sub(/ .*/, "", z); sub(/^[^ ]* /, "", x)
            if (i == ">f..t......" && n++ < 20000) print i " " x
            if (i ~ /^>f[^+]/ && z + 0 >= big + 0 && b++ < 1000) print "@big " x
            next } { print }'
    rc="${PIPESTATUS[0]}"
    return "$rc"
}
# files_clamped_keep - (a new clone, nothing to compare) what the base noted and the source still has as it was: H and P rules -> FU_CLAMP_KEPT, _N, _B
files_clamped_keep() {
    local p sz mt ct x l
    local -A src=() dsk=()
    FU_CLAMP_KEPT='[]'; FU_CLAMP_N=0; FU_CLAMP_B=0
    [[ -n "$FU_BASE" ]] || return 0
    jq -r --arg s "$FU_BASE" --arg r "$FU_RULES_SUM" --argjson max "$UB_FILES_CLAMP_MAX" '[.states[] | select(.state == $s) | .clamped | select(type == "object" and .rules == $r) | .files
        | select(type == "array") | .[] | select(type == "object" and (.path | type == "string" and length > 0 and length < 1000 and (startswith("/") | not)
          and (split("/") | all(. != "" and . != "." and . != "..")) and (test("[\u0000-\u001f\u007f]") | not))
          and (.size | type == "number") and (.mtime | type == "string") and (.ctime | type == "string"))][0:$max][] | "\(.path)\t\(.size)\t\(.mtime)\t\(.ctime)"' <<<"$FU_U" >"$FL_TMP/ck" 2>/dev/null || return 0
    [[ -s "$FL_TMP/ck" ]] || return 0
    cut -f1 "$FL_TMP/ck" | tr '\n' '\0' >"$FL_TMP/ck.list"
    _fl_src_stat "$FL_TMP/ck.list" "${FL_LAYERS[@]}" >"$FL_TMP/ck.src"
    while IFS= read -r -d '' x; do _fl_four "$x"; [[ "$l" == 1 ]] && src[$p]="$sz $mt $ct"; done <"$FL_TMP/ck.src"
    (( ${#src[@]} )) || return 0
    files_job "checking $FU_KEY" _fl_times "$FL_NEU" "$FL_TMP/ck.list" || { files_failed compare "" "its copy could not be looked at"; return 1; }
    while IFS= read -r -d '' x; do dsk[${x#* }]="${x%% *}"; done <"$FL_TMP/out"
    : >"$FL_TMP/ck.kept"
    while IFS=$'\t' read -r p sz mt ct; do
        [[ "${src[$p]:-}" == "$sz $mt $ct" ]] && [[ "${dsk[$p]:-}" == "$UB_FILES_T_MIN" || "${dsk[$p]:-}" == "$UB_FILES_T_MAX" ]] || continue
        printf -- 'H /%s\0P /%s\0' "$(files_lit "$p")" "$(files_lit "$p")" >>"$FL_TMP/rules"
        jq -nc --arg p "$p" --argjson s "$sz" --arg m "$mt" --arg c "$ct" '{path: $p, size: $s, mtime: $m, ctime: $c}' >>"$FL_TMP/ck.kept"
        FU_CLAMP_N=$((FU_CLAMP_N + 1)); FU_CLAMP_B=$((FU_CLAMP_B + sz))
    done <"$FL_TMP/ck"
    FU_CLAMP_KEPT="$(jq -sc . "$FL_TMP/ck.kept")"
    (( FU_CLAMP_N == 0 )) || log "  ($FU_CLAMP_N file(s) with a time the disk can't hold, unchanged in the source: taken from the state $FU_BASE as they are)"
    return 0
}
# files_clamped_check - after the copy: what was taken as it was is in the copy with its size and the nearest time (hidden from rsync, nothing
# else would look at it). 1: it is not (files_why)
_fl_times_size() { cd -- "$1" && { xargs -0r stat --printf '%Y %s %n\0' -- <"$2" 2>/dev/null || :; }; }
files_clamped_check() {
    local x p s t
    local -A want=() got=()
    (( FU_CLAMP_N > 0 )) || return 0
    : >"$FL_TMP/cc.list"
    while IFS=$'\t' read -r p s t; do
        if [[ "$t" == -* ]]; then want[$p]="$UB_FILES_T_MIN $s"; else want[$p]="$UB_FILES_T_MAX $s"; fi
        printf '%s\0' "$p" >>"$FL_TMP/cc.list"
    done < <(jq -r '.[] | "\(.path)\t\(.size)\t\(.mtime)"' <<<"$FU_CLAMP_KEPT")
    files_job "checking $FU_KEY" _fl_times_size "$FL_NEU" "$FL_TMP/cc.list" || { files_failed compare "" "its copy could not be looked at"; return 1; }
    while IFS= read -r -d '' x; do t="${x%% *}"; x="${x#* }"; s="${x%% *}"; x="${x#* }"; got[$x]="$t $s"; done <"$FL_TMP/out"
    for p in "${!want[@]}"; do
        [[ "${got[$p]:-}" == "${want[$p]}" ]] || { files_esc "$p"; files_why compare "$FE" "a file taken as it was from the state before is not so in the copy: $FE"; return 1; }
    done
    return 0
}
# files_clamped_find - right after the copy, before any other files_job (its output still in $FL_TMP/out): what was sent for its time alone and has the nearest time the disk holds -> FU_CLAMP_NEW
files_clamped_find() {
    local x p l sz mt ct
    local -A src=() dsk=()
    FU_CLAMP_NEW='[]'
    : >"$FL_TMP/cf.list"
    while IFS= read -r x; do files_unesc "${x:12}"; [[ "$FE" != *[[:cntrl:]]* ]] && printf '%s\0' "$FE" >>"$FL_TMP/cf.list"; done < <(grep -a '^>f\.\.t\.\.\.\.\.\. ' "$FL_TMP/out")
    [[ -s "$FL_TMP/cf.list" ]] || return 0
    _fl_src_stat "$FL_TMP/cf.list" "${FL_LAYERS[@]}" >"$FL_TMP/cf.src"
    while IFS= read -r -d '' x; do
        _fl_four "$x"
        [[ "$l" == 1 && "${mt%.*}" =~ ^-?[0-9]+$ ]] && (( ${mt%.*} < UB_FILES_T_MIN || ${mt%.*} > UB_FILES_T_MAX )) && src[$p]="$sz $mt $ct"
    done <"$FL_TMP/cf.src"
    (( ${#src[@]} )) || return 0
    files_job "checking $FU_KEY" _fl_times "$FL_NEU" "$FL_TMP/cf.list" || return 0          # only a note for the next night
    while IFS= read -r -d '' x; do dsk[${x#* }]="${x%% *}"; done <"$FL_TMP/out"
    FU_CLAMP_NEW="$(for p in "${!src[@]}"; do
        [[ "${dsk[$p]:-}" == "$UB_FILES_T_MIN" || "${dsk[$p]:-}" == "$UB_FILES_T_MAX" ]] || continue
        read -r sz mt ct <<<"${src[$p]}"
        jq -nc --arg p "$p" --argjson s "$sz" --arg m "$mt" --arg c "$ct" '{path: $p, size: $s, mtime: $m, ctime: $c}'
    done | jq -sc 'sort_by(.path)')"
    return 0
}
# LARGE FILES OF A SHARE THAT CHANGE EVERY TIME (a disk image, a database): each state has them anew as a whole. They are copied like
# everything else, and named: n = in how many states in a row the file differs from the state before (the record's and states.json's «big»: path, size, n; the page
# names them from the third on). files_big - after the copy -> FU_BIG: what rsync just sent and what the base noted, each looked at in the base and in the copy
# _fl_big <base> <neu> <list, NUL> -> «<size> <name>», NUL after each: large in the copy, and another file than in the base
_fl_big() {
    local rel a b
    while IFS= read -r -d '' rel; do
        [[ -f "$1/$rel" && ! -L "$1/$rel" && -f "$2/$rel" && ! -L "$2/$rel" ]] || continue
        a="$(stat -c '%s %.9Y' -- "$1/$rel")" && b="$(stat -c '%s %.9Y' -- "$2/$rel")" || return 1
        if [[ "$a" != "$b" ]] && (( ${b%% *} >= UB_FILES_BIG )); then printf '%s %s\0' "${b%% *}" "$rel"; fi
    done <"$3"
}
files_big() {
    local x
    FU_BIG='[]'
    [[ "$FU_KIND" == "share" && -n "$FU_BASE" ]] || return 0
    while IFS= read -r x; do files_unesc "$x"; printf '%s\0' "$FE"; done < <(grep -a '^@big ' "$FL_TMP/big" | cut -c6-) >"$FL_TMP/big.list"
    jq -c --arg s "$FU_BASE" '[.states[] | select(.state == $s) | .big | select(type == "array") | .[] | select(type == "object" and (.path | type) == "string" and (.n | type) == "number")] | .[0:100]' <<<"$FU_U" >"$FL_TMP/big.old" 2>/dev/null
    [[ -s "$FL_TMP/big.old" ]] || echo '[]' >"$FL_TMP/big.old"
    while IFS= read -r x; do printf '%s\0' "$x" >>"$FL_TMP/big.list"; done < <(jq -r '.[].path | select(test("[\u0000-\u001f\u007f]") | not)' "$FL_TMP/big.old")
    [[ -s "$FL_TMP/big.list" ]] || return 0
    LC_ALL=C sort -zu -o "$FL_TMP/big.list" "$FL_TMP/big.list"
    files_job "checking $FU_KEY" _fl_big "$FU_PATH/$FU_BASE" "$FL_NEU" "$FL_TMP/big.list" || return 0        # only a note
    FU_BIG="$(while IFS= read -r -d '' x; do
        files_esc "${x#* }"; [[ "$FE" == "${x#* }" ]] || continue
        jq -nc --arg p "$FE" --argjson s "${x%% *}" '{path: $p, size: $s}'
    done <"$FL_TMP/out" | jq -sc --slurpfile o "$FL_TMP/big.old" --argjson max "$UB_FILES_BIG_MAX" '($o[0] | map({key: .path, value: .n}) | from_entries) as $n
        | map(select(.path | length < 1000) | . + {n: (($n[.path] // 0) + 1)}) | sort_by(-.size) | .[0:$max]')"
    [[ -n "$FU_BIG" ]] || FU_BIG='[]'
    return 0
}
files_src_ino() { local l; for l in "${FL_LAYERS[@]}"; do [[ -e "$l$1" || -L "$l$1" ]] && { stat -c '%d:%i' -- "$l$1" 2>/dev/null; return 0; }; done; return 0; }
# _fl_linked <neu> <list, NUL> <output> - the list, and every further name in neu of the same files
_fl_linked() {
    local rel h i
    local -a a=()
    cat -- "$2" >"$3"
    while IFS= read -r -d '' rel; do
        [[ -f "$1/$rel" && ! -L "$1/$rel" ]] || continue
        read -r h i <<<"$(stat -c '%h %i' -- "$1/$rel")"
        [[ "$h" =~ ^[0-9]+$ ]] || return 1
        (( h > 1 )) && a+=( -o -inum "$i" )
    done <"$2"
    (( ${#a[@]} == 0 )) || find "$1" -xdev -type f \( "${a[@]:1}" \) -printf '%P\0' >>"$3"
}
# _fl_back <neu> <the base, or ""> <list, NUL> <RAM folder> <output> - each of them as it was in the base (a reflink copy), or not there.
# Nothing of tonight's half-read file stays. <output>: «1<name>» from the base, «0<name>» not there. The folders around keep their time
_fl_back() {
    local rel p par
    : >"$5"
    while IFS= read -r -d '' rel; do
        _fl_alive || return 1
        p="$1/$rel"; par="${p%/*}"
        if [[ ! -d "$par" || -L "$par" ]]; then printf '0%s\0' "$rel" >>"$5"; continue; fi
        touch -r "$par" -- "$4/ref" || return 1
        rm -rf --one-file-system -- "$p" || return 1
        if [[ -n "$2" ]] && [[ -e "$2/$rel" || -L "$2/$rel" ]]; then
            cp -a --no-preserve=links --reflink=always -T -- "$2/$rel" "$p" || return 1
            printf '1%s\0' "$rel" >>"$5"
        else printf '0%s\0' "$rel" >>"$5"; fi
        touch -r "$4/ref" -- "$par" || return 1
    done <"$3"
    return 0
}
# files_put_back - FM_FILES, FM_DIRS (named in the record) and what vanished (only counted) -> FU_MISSED
files_put_back() {
    local x from base="" dir esc
    local -A named=()
    [[ -z "$FU_BASE" ]] || base="$FU_PATH/$FU_BASE"
    : >"$FL_TMP/miss"
    for x in "${!FM_FILES[@]}"; do printf '%s\0' "$x" >>"$FL_TMP/miss"; done
    if [[ -s "$FL_TMP/miss" ]]; then
        files_job "putting back in $FU_KEY" _fl_linked "$FL_NEU" "$FL_TMP/miss" "$FL_TMP/miss2" || { files_failed putback "" "what could not be read could not be put back"; return 1; }
        while IFS= read -r -d '' x; do FM_FILES[$x]=1; done <"$FL_TMP/miss2"
    fi
    : >"$FL_TMP/miss"
    for x in "${!FM_FILES[@]}" "${!FM_DIRS[@]}"; do named[$x]=1; printf '%s\0' "$x" >>"$FL_TMP/miss"; done
    for x in "${!FU_GONE[@]}"; do [[ -n "${named[$x]:-}" ]] || printf '%s\0' "$x" >>"$FL_TMP/miss"; done
    [[ -s "$FL_TMP/miss" ]] || return 0
    files_job "putting back in $FU_KEY" _fl_back "$FL_NEU" "$base" "$FL_TMP/miss" "$FL_TMP" "$FL_TMP/back" \
        || { log_file "  ($(head -n 2 "$FL_TMP/err" | tr '\n' ' '))"; files_failed putback "" "what could not be read could not be put back"; return 1; }
    # (through files, never as an argument: a hundred long names are more than one argument may be)
    jq -c --arg s "$FU_BASE" '[.states[] | select(.state == $s) | .missed[] | {key: .path, value: .from}] | from_entries' <<<"$FU_U" >"$FL_TMP/missed.old" && [[ -s "$FL_TMP/missed.old" ]] || echo '{}' >"$FL_TMP/missed.old"
    while IFS= read -r -d '' x; do
        from=""; [[ "${x:0:1}" == "1" ]] && from="$FU_BASE"
        x="${x:1}"; [[ -n "${named[$x]:-}" ]] || continue
        dir=""; [[ -n "${FM_DIRS[$x]:-}" ]] && dir=1
        files_esc "$x"; esc=""; [[ "$FE" == "$x" ]] || esc=1
        jq -nc --arg p "$FE" --arg from "$from" --arg dir "$dir" --arg esc "$esc" --arg why "${FU_HOLES[$x]:-}" --slurpfile o "$FL_TMP/missed.old" \
            '$o[0] as $old | {path: $p, from: (if $from == "" then null elif $old | has($p) then $old[$p] else $from end)} + (if $dir == "" then {} else {dir: true} end) + (if $esc == "" then {} else {escaped: true} end) + (if $why == "" then {} else {why: $why} end)'
    done <"$FL_TMP/back" >"$FL_TMP/missed.l"
    FU_MISSED="$(jq -sc 'sort_by(.path)' "$FL_TMP/missed.l")"
    return 0
}
# files_esc <name> -> FE: a name for a record - bytes that are no text as rsync writes them («\#012»)
files_esc() {
    local LC_ALL=C s="$1" i c
    if [[ "$s" != *[[:cntrl:]]* ]] && { [[ "$s" != *[!\ -~]* ]] || printf '%s' "$s" | iconv -f UTF-8 -t UTF-8 >/dev/null 2>&1; }; then FE="$s"; return 0; fi
    FE=""
    for (( i = 0; i < ${#s}; i++ )); do
        c="${s:i:1}"
        if [[ "$c" == [\ -~] ]]; then FE+="$c"; else printf -v c '\\#%03o' "$(( $(printf '%d' "'$c") & 255 ))"; FE+="$c"; fi
    done
}
# files_stats -> FU_FILES, FU_BYTES: the unit's files and their size, as rsync counted them in the source
files_stats() {
    FU_FILES="$(sed -n 's/^Number of files: .*(.*reg: \([0-9]*\).*/\1/p' "$FL_TMP/out")"; [[ -n "$FU_FILES" ]] || FU_FILES=0
    FU_BYTES="$(sed -n 's/^Total file size: \([0-9]*\) bytes.*/\1/p' "$FL_TMP/out")"
    is_uint "$FU_FILES" && is_uint "$FU_BYTES"
}

# files_suspect -> FU_SUSPECT: null, or why this state looks like a loss, against the newest one: more than half of the files
# gone and at least 1000, the bytes below half and at least UB_FILES_LOST gone (a log that was rotated is no loss), a disk of the VM gone that its definition still names, or a pool or disk that held a
# part of it no longer known at all (assigned and not mounted: held, files_disks_there) and fewer files than before, however few - that
# last one only while parts.sh has no memory of its shares: with it such a unit is held until the user's word, and after it nothing is suspicious.
# Emptied on purpose (files_meant): files and bytes say nothing new
_fl_lost() { local N="$1" neu="$2" x; shift 2; for x in "$@"; do [[ -f "$N/$x" && ! -e "$neu/$x" ]] && printf '%s\n' "$x"; done >"$FL_TMP/lost"; return 0; }
files_suspect() {
    local of ob why='[]' x l disks='[]'
    local -a ds=()
    FU_SUSPECT=null
    [[ -n "$FU_N" ]] || return 0
    read -r of ob <<<"$(jq -r '"\(.files) \(.bytes)"' <<<"$FU_NJ")"
    [[ -n "$FU_MEANT" ]] || ! (( FU_FILES * 2 < of && of - FU_FILES >= 1000 )) || why="$(jq -c '. + ["files"]' <<<"$why")"
    [[ -n "$FU_MEANT" ]] || ! (( FU_BYTES * 2 < ob && ob - FU_BYTES >= UB_FILES_LOST )) || why="$(jq -c '. + ["bytes"]' <<<"$why")"
    if (( FU_FILES < of )) && ! files_parts "${FU_SHARES[@]}"; then
        while IFS= read -r x; do
            [[ -z "$x" || -n "${INV_BASE_PATH[$x]:-}" ]] || files_meant "base:$x" || { why="$(jq -c '. + ["disk"]' <<<"$why")"; log "  ($x held a part of $FU_KEY and is no longer there)"; break; }
        done <<<"$(jq -r '.bases[]' <<<"$FU_NJ")"
    fi
    if [[ "$FU_KIND" == "vm" && -n "$FU_PKG" ]]; then
        for l in "${FL_LAYERS[@]}"; do
            [[ -f "$l$FU_PKG/manifest.json" ]] || continue
            while IFS= read -r x; do
                [[ "$x" == "$UB_MNT/"*/*/?* ]] || continue
                x="${x#"$UB_MNT"/}"; ds+=( "${x#*/}" )
            done <<<"$(jq -r '.disks[]?.source // empty | strings' "$l$FU_PKG/manifest.json" 2>/dev/null)"
            break
        done
        if (( ${#ds[@]} )); then
            files_do "$UB_FILES_DO" _fl_lost "$FU_PATH/$FU_N" "$FL_NEU" "${ds[@]}" || { files_failed compare "" "the VM's disks could not be looked at"; return 1; }
            if [[ -s "$FL_TMP/lost" ]]; then why="$(jq -c '. + ["vm_disk"]' <<<"$why")"; disks="$(jq -nRc '[inputs]' "$FL_TMP/lost")"; fi
        fi
    fi
    [[ "$why" != '[]' ]] || return 0
    FU_SUSPECT="$(jq -nc --argjson why "$why" --arg against "$FU_N" --argjson of "$of" --argjson ob "$ob" --argjson f "$FU_FILES" --argjson b "$FU_BYTES" --argjson d "$disks" \
        '{why: $why, against: $against, files: [$of, $f], bytes: [$ob, $b], disks: $d}')"
}

# _fl_name <unit> <run's minute> <the run's start> <output> - the state's name: the run's minute, or the next free one - never over
_fl_name() {
    local s="$2" i=0
    while [[ -e "$1/$s" || -L "$1/$s" || -e "$1/.uso/$s.json" || -L "$1/.uso/$s.json" ]]; do
        i=$((i+1)); (( i <= 1440 )) || return 1
        s="$(date -d "@$(( $3 + 60 * i ))" +%Y-%m-%d_%H%M)" || return 1
    done
    printf '%s' "$s" >"$4"
}
# _fl_commit <unit> <date> <record in RAM> - 0: the state exists. 3: the name is taken; 4: the rename did nothing (mv -n says 0
# all the same): .uso/neu must be gone and the new folder be it
_fl_commit() {
    local U="$1" s="$2" ino
    [[ -d "$U/.uso/neu" && ! -L "$U/.uso/neu" ]] && ino="$(stat -c %i -- "$U/.uso/neu")" || return 1
    [[ ! -e "$U/$s" && ! -L "$U/$s" && ! -e "$U/.uso/$s.json" && ! -L "$U/.uso/$s.json" ]] || return 3
    _fl_put "$3" "$U/.uso/$s.json" && _fl_alive || return 1
    mv -nT -- "$U/.uso/neu" "$U/$s"
    [[ ! -e "$U/.uso/neu" && -d "$U/$s" && "$(stat -c %i -- "$U/$s")" == "$ino" ]] || return 4
    sync -- "$U" "$U/.uso" || return 5
    rm -f -- "$U/.uso/neu.json"
    return 0
}
files_json_list() { if (( $# )); then printf '%s\0' "$@" | jq -Rsc 'split("\u0000")[:-1]'; else printf '[]'; fi; }
files_commit() {
    local rc bases conf x
    local -a hid=()
    FL_PHASE=""                                            # no checkpoint of the loop meanwhile; a stop here leaves .uso/neu and its last one
    files_sync || { files_failed sync; return 1; }
    files_there || { files_failed changed; return 1; }
    files_source_again || return 1
    if files_vm_full; then
        FU_ROOM=null
        files_do "$UB_FILES_READ" du -s --block-size=1 -- "$FL_NEU" && read -r x _ <"$FL_TMP/do" && is_uint "$x" && FU_ROOM="$x"
        [[ -z "$FL_GIVE" ]] || { files_failed; return 1; }
    fi
    files_do "$UB_FILES_DO" _fl_name "$FU_PATH" "${TS:0:4}-${TS:4:2}-${TS:6:2}_${TS:9:4}" "$STARTED_AT" "$FL_TMP/name" || { files_failed name "" "no free name for the new state"; return 1; }
    FU_STATE="$(cat "$FL_TMP/name")"
    [[ "$FU_STATE" =~ $UB_FILES_STATE_RE ]] || { files_why name "" "no free name for the new state"; return 1; }
    bases="$(printf '%s\n' "$FU_BASES" | jq -Rsc 'split("\n") | map(select(length > 0))')"
    conf="$(jq -r '.confirmed' <<<"$FU_U")"; is_uint "$conf" || conf=0
    # a share emptied on purpose: the same word for every loss before - its older states age as ever (an app has more folders than that one)
    [[ -z "$FU_MEANT" || "$FU_KIND" != "share" ]] || conf="$FU_SEQ"
    printf '%s\n' "$FU_MISSED" >"$FL_TMP/missed.json"
    for x in "${FU_HIDDEN[@]}"; do files_esc "$x"; hid+=( "$FE" ); done
    files_json_list "${hid[@]}" >"$FL_TMP/hidden.json"
    # the times the disk can't hold: what was taken as it was and what was found tonight, as many as fit
    jq -nc --argjson k "$FU_CLAMP_KEPT" --argjson n "$FU_CLAMP_NEW" --arg r "$FU_RULES_SUM" --argjson max "$UB_FILES_CLAMP_MAX" \
        '($k + $n | unique_by(.path)) as $f | if ($f | length) == 0 or $r == "" then null
         else {rules: $r, files: (reduce $f[] as $x ([]; if length < $max and ([.[].path | length] | add // 0) + ($x.path | length) < 200000 then . + [$x] else . end))} end' >"$FL_TMP/clamped.json"
    jq -nc --arg state "$FU_STATE" --argjson seq "$FU_SEQ" --arg kind "$FU_KIND" --arg name "$FU_NAME" --argjson place "$FU_PLACE" --arg run "$TS" \
        --argjson started "$FU_STARTED" --argjson copy "$FL_COPY" --argjson finished "$(date +%s)" --argjson src "$FU_SOURCE_T" --arg engine "$UB_VERSION" \
        --argjson files "$FU_FILES" --argjson bytes "$FU_BYTES" --argjson parts "$(files_json_list "${FU_PARTS[@]}")" --argjson empty "$(files_json_list "${FU_EMPTY[@]}")" \
        --argjson bases "$bases" --slurpfile missed "$FL_TMP/missed.json" --argjson vanished "$FU_VANISHED" --argjson live "$(files_json_list "${FU_LIVE[@]}")" \
        --slurpfile hidden "$FL_TMP/hidden.json" --slurpfile clamped "$FL_TMP/clamped.json" --argjson suspect "$FU_SUSPECT" --argjson conf "$conf" --arg base "$FU_BASE" --arg server "$FL_SERVER" \
        --argjson big "$FU_BIG" --argjson room "$FU_ROOM" \
        '{v: 1, state: $state, seq: $seq, unit: {kind: $kind, name: $name, place: $place}, run: $run, started: $started, copy_from: $copy, finished: $finished,
          source_time: $src, engine: $engine, base: (if $base == "" then null else $base end), files: $files, bytes: $bytes, parts: $parts, empty: $empty, bases: $bases,
          missed: $missed[0], hidden: $hidden[0], clamped: $clamped[0], vanished: $vanished, live: $live, suspect: $suspect, confirmed: (if $conf == 0 then null else $conf end), server_id: $server, complete: true}
         + (if $kind == "vm" then {full: true, room: $room} else {} end) + (if ($big | length) == 0 then {} else {big: $big} end)' \
        >"$FL_TMP/state.json" && [[ -s "$FL_TMP/state.json" ]] || { files_why record "" "the new state's record could not be made"; return 1; }
    # what _fl_scan and files_judge would not take back must not become a state
    (( $(stat -c %s -- "$FL_TMP/state.json") <= 1048576 )) && jq -e 'all(.missed[]; (.path | length) < 5000) and all(.hidden[]; length < 5000)' "$FL_TMP/state.json" >/dev/null \
        || { files_why record "" "the names of what could not be read are too long for its record"; return 1; }
    files_write _fl_commit "$FU_PATH" "$FU_STATE" "$FL_TMP/state.json"; rc=$?
    (( rc == 0 )) && { unset 'FL_BEGUN[$FU_DIR]'; return 0; }
    (( rc != 1 )) || files_room_gone                           # only before the rename: after it a «no space» is a lost write like any other
    [[ -n "$FL_GIVE" ]] || files_gone
    (( rc == 3 )) || FL_GIVE="${FL_GIVE:-sync}"                # nobody knows what the disk took: no further step on it in this run
    files_failed commit "" "the new state could not be put in its place (step $rc)"
}
# files_keep - the unit has no new state, its copy stays: synced and noted as clean, the next run goes on there
files_keep() {
    [[ -z "$FL_GIVE" ]] || return 1
    FL_CHECK="$(date +%s)"; FL_PHASE="copy"; files_neu_json "$FL_TMP/neu.json" clean; FL_PHASE=""
    files_write _fl_checkpoint "$FL_TMP/neu.json" "$FL_NEU" "$FL_NEU.json" && return 0
    grep -q '^sync: ' "$FL_TMP/do" || files_room_gone          # no room for the record; «no space» from a sync is a lost write
    [[ -n "$FL_GIVE" ]] || files_gone || FL_GIVE="sync"
    return 1
}

# WHAT THE SNAPSHOT DOES NOT HOLD. A btrfs subvolume inside the source (Unraid makes one for a new VM), a ZFS dataset that is locked or not mounted, anything
# else mounted in a share: in the snapshot each is an empty folder, and rsync copies an empty folder without a word - from the first night
# on nothing looks like a loss, later the good copy would be deleted and age out. Whatever the inventory mounts itself (child
# datasets of the plan) is there and no hole; what the user leaves out (exclude_dataset, an ignore rule) is none either.
# files_zfs <pool ...> -> FZ: «mounted<TAB>canmount<TAB>dataset<TAB>mount point» for every dataset - of every pool: one can belong into another's share -;
# 1: zfs did not say. A pool that sleeps is asked nothing: what the run's inventory knows of it, and the mount table, say the same. The pools given
# (those the copy was just read from) are always asked
FZ=""
files_zfs() {
    local d="${UB_ZFS_KSTAT:-}" i n
    local -A all=()
    local -a ask=()
    FZ=""
    [[ -z "$d" && "$UB_MNT" == /mnt ]] && d=/proc/spl/kstat/zfs
    if [[ -n "$d" && -d "$d" ]]; then for i in "$d"/*/; do [[ ! -d "$i" ]] || { i="${i%/}"; all[${i##*/}]=1; }; done
    else
        for i in "${!MT_TARGET[@]}"; do [[ "${MT_FSTYPE[$i]}" != "zfs" ]] || all[${MT_SOURCE[$i]%%[/@]*}]=1; done
        for i in "${!ZDS_MP[@]}"; do all[${i%%/*}]=1; done
    fi
    for n in "$@"; do [[ -z "$n" ]] || all[$n]=1; done
    for n in "${!all[@]}"; do
        if in_list "$n" "$@" || ! ub_base_asleep "$n"; then ask+=( "$n" ); continue; fi
        for i in "${!ZDS_MP[@]}"; do
            [[ "${i%%/*}" != "$n" ]] || FZ+="$(mounted_at "$i" "${ZDS_MP[$i]}" && echo yes || echo no)"$'\t'"${ZDS_CAN[$i]}"$'\t'"$i"$'\t'"${ZDS_MP[$i]}"$'\n'
        done
    done
    (( ${#ask[@]} )) || return 0
    i="$(timeout 60 zfs list -H -p -r -t filesystem -o mounted,canmount,name,mountpoint "${ask[@]}" 2>/dev/null)" || return 1
    FZ+="$i"
}
# files_holes -> FU_HOLES: path below the unit => subvolume | dataset | mount («.»: the unit as a whole). 1: not to be told
declare -gA FU_HOLES=()
files_holes() {
    local s b layer p at t i x rel mnt can name q docker zfs=""
    local -a excl=() pools=()
    local -A got=()
    FU_HOLES=()
    [[ "$FU_KIND" != "flash" ]] || return 0
    # Docker's own folder («Docker data-root: directory»): its images and containers are hundreds of subvolumes, datasets and mounts, all made again
    # from the templates - never the user's files
    docker="$(sed -n 's/^DOCKER_IMAGE_FILE="\{0,1\}\([^"]*\).*/\1/p' "$UB_BOOT/config/docker.cfg" 2>/dev/null | tail -n 1)"
    docker="${docker#"$UB_MNT"/*/}"; docker="${docker%/}"
    mounts_load
    while IFS= read -r b; do [[ "${INV_BASE_FS[$b]:-}" != "zfs" ]] || pools+=( "${INV_BASE_SRC[$b]%%/*}" ); done < <(for s in "${FU_SHARES[@]}"; do share_bases "$s"; done)
    for s in "${FU_SHARES[@]}"; do
        mapfile -t excl < <(cfg_list "share|$s|exclude_dataset")
        while IFS='|' read -r b _ layer _; do
            [[ -n "$b" ]] || continue
            p="${INV_BASE_PATH[$b]}/$s"; at="$MOUNT_ROOT/$s"; [[ "${SHARE_MOUNTED[$s]:-}" != "split" ]] || at+="/$b"
            for i in "${!MT_TARGET[@]}"; do
                t="${MT_TARGET[$i]}"
                [[ "$t" == "$p/"* && "$t" != */.zfs/* && ! "${MT_FSTYPE[$i]}" =~ ^(overlay|tmpfs|ramfs|nsfs)$ ]] && ! files_left_out "${MT_SOURCE[$i]}" "${excl[@]}" && files_hole "$s" "$at" "$p" "${t#"$p"/}" && got[$s/${t#"$p"/}]=mount
            done
            case "${INV_BASE_FS[$b]:-}" in
                btrfs)
                    # the run's own list (common.sh): not other tools' read-only snapshots, nor what the office put away
                    x="$(btrfs_subvols "$b")" || return 1
                    while IFS='|' read -r _ rel; do
                        [[ "$rel" == "$s/"* ]] && ! files_away "$s" "${rel#"$s"/}" "$b" && ! files_sub_off "$b" "$rel" && files_hole "$s" "$at" "$p" "${rel#"$s"/}" && got[$rel]=subvolume
                    done <<<"$x" ;;
                zfs)
                    [[ -n "$zfs" ]] || { files_zfs "${pools[@]}" || return 1; zfs=1; }
                    while IFS=$'\t' read -r mnt can name q; do
                        # however small it is: what lies in it can't be seen while it is not mounted
                        [[ "$mnt" == "no" && "$can" == "on" && ( "$q" == "$p" || "$q" == "$p/"* ) ]] && ! files_left_out "$name" "${excl[@]}" || continue
                        rel="${q#"$p"}"; rel="${rel#/}"
                        ! files_away "$s" "$rel" "$b" || continue
                        if [[ -z "$rel" ]] || ! mountpoint -q "$at/$rel" 2>/dev/null; then got[$s${rel:+/$rel}]=dataset; fi
                    done <<<"$FZ" ;;
            esac
        done <<<"${INV_LOCS[$s]:-}"
    done
    (( ${#got[@]} )) || return 0
    # which of them the unit has: a share all of its own, an app or a VM what lies in (or around) one of its folders
    rm -rf -- "$FL_TMP/holes"; mkdir -p "$FL_TMP/holes" "$FL_TMP/empty" || return 1
    for x in "${!got[@]}"; do
        [[ "$docker" == */* && ( "$x" == "$docker" || "$x" == "$docker/"* ) ]] && { unset 'got[$x]'; continue; }
        if [[ "$FU_KIND" == "share" ]]; then
            if [[ "$x" == "$FU_NAME" ]]; then FU_HOLES=( [.]="${got[$x]}" ); return 0; fi
            mkdir -p -- "$FL_TMP/holes/${x#*/}" || return 1
        else
            for p in "${FU_PARTS[@]}"; do
                if [[ "$p" == "$x" || "$p" == "$x/"* ]]; then FU_HOLES=( [.]="${got[$x]}" ); return 0; fi
                [[ "$x" != "$p/"* ]] || mkdir -p -- "$FL_TMP/holes/$x" || return 1
            done
        fi
    done
    # rsync itself says which of them the ignore rules leave out; of two inside one another the outer one counts
    LC_ALL=C timeout 60 rsync -rn --from0 "--filter=. $FL_TMP/rules" '--out-format=%n' "$FL_TMP/holes/" "$FL_TMP/empty/" >"$FL_TMP/holes.l" 2>/dev/null || return 1
    while IFS= read -r x; do
        files_unesc "${x%/}"; x="$FE"; [[ "$FU_KIND" != "share" ]] || x="$FU_NAME/$x"
        [[ -n "${got[$x]:-}" ]] || continue
        p="$x"; while [[ "$p" == */* ]]; do p="${p%/*}"; [[ -z "${got[$p]:-}" ]] || continue 2; done
        if [[ "$FU_KIND" == "share" ]]; then FU_HOLES[${x#*/}]="${got[$x]}"; else FU_HOLES[$x]="${got[$x]}"; fi
    done <"$FL_TMP/holes.l"
    return 0
}
# files_left_out <dataset> <exclude_dataset ...> - nobody misses it: as plan_build and parts_look have it (a VM set to off, what Mr. Restori put aside, one
# that held no file when it was noted, one at whose place the original is mounted, the storeroom, a partner's copy). 2.94: a copy made with zfs send is no
# longer guessed (parts.sh 2.87.3) - with the engine's snapshots on it it holds the unit until the click (files_part), then files_away leaves it out
files_left_out() { [[ -n "$1" ]] && { [[ -n "${PLAN_EXCL[$1]:-}${PARTS_OUT[$1]:-}${PARTS_LEFT[$1]:-}" ]] || in_list "$@" || _parent_excluded "$@" || ! ub_prune_own "$1"; }; }
# files_sub_off <pool or disk> <share/folder> - the folder is that of a VM set to off, and of no other (as unheld_scan has it)
files_sub_off() {
    local n off=""
    for n in "${VM_NAMES[@]}"; do
        grep -Fxq -- "$1|$2" <<<"${VM_SUBVOL[$n]:-}" || continue
        [[ "$(vm_mode "$n")" == "off" ]] || return 1
        off=1
    done
    [[ -n "$off" ]]
}
# files_hole <share> <where the copy reads it> <where it lives> <path below> - there is something on the server and nothing in what the copy reads
files_hole() {
    local at="$2/$4"
    [[ -d "$at" && -d "$3/$4" ]] && ! mountpoint -q "$at" 2>/dev/null && ! files_empty "$3/$4" || return 1
    [[ "${SHARE_MOUNTED[$1]:-}" == "overlay" ]] || files_empty "$at"         # merged from several pools: another one's files may lie there
}
files_hole_text() {
    case "$1" in
        subvolume) printf 'a btrfs subvolume of its own, not in the snapshot' ;;
        dataset)   printf 'a ZFS dataset that is not mounted (locked?)' ;;
        *)         printf 'something else is mounted there, not in the snapshot' ;;
    esac
}

# files_read_judge <rsync's exit code> - may what rsync left become a state? FM_FILES and FM_DIRS: not read, FU_GONE: vanished.
#   exit 23   a share: yes, each of them as in the state before, and named. The backup place (below its folder), the flash, an app,
#             a VM: no - a database of many files mixed from two nights is worthless, and nobody can tell which file matters
#   exit 24   only where the source is read live (the share itself, or that folder of the app); a snapshot loses no files
files_read_judge() {
    local rc="$1" x below="" n
    # the process that writes ends at once on a full disk, and its «no space» can be lost: all rsync says then is «Broken pipe» (3.5.2)
    if [[ -z "$FE_FULL" ]] && { [[ -n "$FE_BAD" ]] || (( rc != 0 && rc != 23 && rc != 24 )); } && files_free; then
        if (( FL_AVAIL < UB_FILES_ROOM || FL_AVAIL < 16777216 )); then FE_FULL=1
        elif [[ -z "$FE_DISK" ]] && { (( rc >= 10 && rc <= 12 )) || [[ "$FE_BAD" == *'Broken pipe'* ]]; }; then
            # (the writer gone, said no more) its half file is gone already and the room is back: would what is left to copy have fitted?
            if files_need_from neu; then (( FU_BYTES_FROM + UB_FILES_ROOM <= FL_AVAIL )) || FE_FULL=1
            elif [[ -n "$FL_GIVE" ]]; then files_failed; return 1; fi
        fi
    fi
    [[ -z "$FE_FULL" ]] || { FL_GIVE="full"; files_failed; return 1; }
    [[ -z "$FE_DISK" ]] || { files_why disk "" "an error on the disk itself: ${FE_DISK:0:300}"; return 1; }
    [[ -z "$FE_BAD" ]] || { files_why rsync "" "${FE_BAD:0:300}"; return 1; }
    case "$rc" in 0|23|24) ;; *) files_why rsync "" "rsync ended with exit code $rc"; return 1 ;; esac
    FM_FILES=(); FM_DIRS=(); FU_GONE=(); FU_VANISHED="$FE_NGONE"
    for x in "${!FE_FILES[@]}"; do FM_FILES[$x]=1; done
    for x in "${!FE_DIRS[@]}"; do FM_DIRS[$x]=1; done
    for x in "${!FE_GONE[@]}"; do FU_GONE[$x]=1; done
    n=$(( ${#FM_FILES[@]} + ${#FM_DIRS[@]} ))
    [[ -z "$FE_AGAIN" ]] || { files_why rsync "" "${FE_AGAIN:0:300}"; return 1; }
    (( rc != 23 || n > 0 )) || { files_why rsync "" "rsync ended with exit code 23 and named nothing"; return 1; }
    files_holes || { files_why not_in_snapshot "" "what its snapshot does not hold could not be asked (btrfs, zfs)"; return 1; }
    for x in "${!FU_HOLES[@]}"; do
        files_esc "$x"
        if [[ "$FU_KIND" != "share" || "$x" == "." ]]; then files_why not_in_snapshot "$FE" "$([[ "$x" == "." ]] && echo "its folder" || echo "$FE"): $(files_hole_text "${FU_HOLES[$x]}")"; return 1; fi
        log "  '$FE': $(files_hole_text "${FU_HOLES[$x]}") - its last copy is kept"
        FM_DIRS[$x]=1
    done
    n=$(( ${#FM_FILES[@]} + ${#FM_DIRS[@]} ))
    [[ "$FU_PLACE" == "true" ]] && below="$(dumps_rel)"
    if (( n > 0 )); then
        for x in "${!FM_FILES[@]}" "${!FM_DIRS[@]}"; do break; done
        [[ "$FU_KIND" == "share" ]] || { files_esc "$x"; files_why unreadable "$FE" "$FE can't be read ($n in all)"; return 1; }
        if [[ -n "$below" ]]; then
            for x in "${!FM_FILES[@]}" "${!FM_DIRS[@]}"; do
                [[ "$x" == "$below" || "$x" == "$below/"* || "$below" == "$x/"* ]] && { files_esc "$x"; files_why unreadable "$FE" "$FE in the backup place can't be read"; return 1; }
            done
        fi
        (( n <= UB_FILES_MISSED )) || { files_esc "$x"; files_why unreadable_many "$n" "$n files can't be read, $FE among them"; return 1; }
    fi
    [[ -z "$FE_NODEL" ]] || { files_why not_deleted "" "rsync did not delete what is gone on the server - the copy would have had more than the share"; return 1; }
    if (( FU_VANISHED > 0 )); then
        case "$FU_KIND" in
            share)  [[ "${SHARE_MOUNTED[$FU_NAME]:-}" == "live" ]] || { files_why vanished "$FU_VANISHED" "$FU_VANISHED files vanished from a snapshot - something was unmounted"; return 1; } ;;
            app)    ;;
            *)      files_why vanished "$FU_VANISHED" "$FU_VANISHED files vanished while it was read"; return 1 ;;
        esac
        if [[ "$FU_KIND" == "app" || -n "$below" ]]; then
            (( FU_VANISHED <= 1000 )) || { files_why vanished "$FU_VANISHED" "$FU_VANISHED files vanished while it was read"; return 1; }
            for x in "${!FU_GONE[@]}"; do
                if [[ -n "$below" ]]; then [[ "$x" != "$below/"* ]] && continue
                else [[ "${SHARE_MOUNTED[${x%%/*}]:-}" == "live" && ( -z "$FU_PKG" || "$x" != "$FU_PKG/"* ) ]] && continue; fi
                files_esc "$x"; files_why vanished "$FE" "$FE vanished while it was read"; return 1
            done
        fi
    fi
    return 0
}
# files_pass -> FP_RC: the copy itself, with its errors sorted. A second pass where the first can't be enough:
#   * rsync deletes nothing more once something could not be listed (FE_NODEL): what is gone on the server, moved or left out by a new rule
#     would stay in the copy. Again with --ignore-errors: then also what it did not see goes - every name of that is known (FE_FILES, FE_DIRS)
#     and put back from the state before (files_put_back). Not in the first pass: of a source that breaks down as a whole nothing is deleted
#   * FE_AGAIN. 1: ended (files_failed has the reason)
FP_RC=0
files_pass() {
    local rc
    files_write _fl_teil "$FU_PATH/.uso" make || { files_room_gone; files_failed folder "" "the folder for the file being written could not be made"; return 1; }
    files_passes; rc=$?
    # what an rsync that was ended left there (it may be a whole VM disk, and the room may be short)
    [[ -n "$FL_GIVE" && "$FL_GIVE" != "full" ]] || files_write _fl_teil "$FU_PATH/.uso" || [[ -n "$FL_GIVE" ]] || files_gone || log_file "  ($FU_KEY: .uso/weg-teil stays until the next run)"
    return "$rc"
}
files_passes() {
    local i
    for i in 1 2 3; do
        FL_PHASE="copy"
        files_job "copying $FU_KEY" _fl_rsync_items "${FL_RS[@]}" '--out-format=%i %l %n' "${FL_LAYERS[@]}" "$FL_NEU/"; FP_RC=$?
        FL_PHASE=""
        grep -v '^@end ' "$FL_TMP/err" >>"${LOG_FILE:-/dev/null}"
        if (( FP_RC == 125 )) && [[ -n "$FL_WHY" ]]; then files_failed stopped; return 1; fi
        files_errs "$FL_TMP/err"
        [[ -z "$FE_BAD$FE_DISK$FE_FULL" ]] && (( FP_RC == 0 || FP_RC == 23 || FP_RC == 24 )) || return 0
        if [[ "$FU_KIND" == "share" ]] && ! in_list --ignore-errors "${FL_RS[@]}" && [[ -n "$FE_NODEL$FE_LIST" ]] \
            && (( ${#FE_FILES[@]} + ${#FE_DIRS[@]} <= UB_FILES_MISSED )); then
            log "  (something can't be read: rsync then deletes nothing more - once more, with what is gone on the server)"
            FL_RS+=( --ignore-errors )
        elif [[ -z "$FE_AGAIN" ]]; then return 0; fi
    done
    return 0
}
# files_unit_copy - 0: a new state. 1: none - FU_HELD (nothing on the disk was touched) or FU_FAIL says why
files_unit_copy() {
    local ph tries
    # what the unit before left mounted there would be read as a part of this one (a share and the flash are read where they are)
    files_unbind || [[ "$FU_KIND" =~ ^(share|flash)$ ]] || { files_hold stage "" "something of the unit before is still mounted in $UB_STAGE/files"; return 1; }
    files_part || return 1
    [[ "$FU_KIND" == "flash" ]] || layout_base_rules_say "$FU_KIND" "$FU_NAME"      # a rule with a pool's name leaves nothing out here either
    files_rules "$FU_KIND" "$FU_NAME" || { files_hold rule "$FU_RULE" "its ignore rule '$FU_RULE' can't be followed for certain on this disk"; return 1; }
    files_source || return 1
    files_hidden || return 1
    files_there || { files_failed changed; return 1; }
    ph="$(jq -r '.neu.phase // ""' <<<"$FU_U")"; tries="$(jq -r '.neu.tries // 0' <<<"$FU_U")"
    # (a VM's copy has nothing to begin anew from, as a first one: it goes on however often - but not one of the old kind, with another state's blocks in it)
    if [[ "$ph" == "copy" ]] && files_vm_full && [[ "$(jq -r '.neu.base // ""' <<<"$FU_U")" != "" ]]; then
        log "  (an unfinished copy of an earlier version, with blocks of an older state in it - begun anew as a full copy)"
        files_neu_drop "$FU_DIR" || { files_failed drop "" "an unfinished copy could not be put away"; return 1; }
        ph=""
    fi
    if [[ -n "$ph" ]] && { [[ "$ph" != "copy" ]] || { [[ -n "$FU_N" ]] && ! files_vm_full && (( tries >= UB_FILES_TRIES )); }; }; then
        [[ "$ph" != "copy" ]] || log "  (an unfinished copy did not become whole in $tries runs - dropped and begun anew from the state $FU_N)"
        files_neu_drop "$FU_DIR" || { files_failed drop "" "an unfinished copy could not be put away"; return 1; }
        ph=""
    fi
    FU_DOUBT=""
    if [[ -n "$ph" ]] && jq -e --argjson un "$FL_UNCLEAN" '.neu.run as $r | any($un[]; . == $r)' <<<"$FU_U" >/dev/null; then
        FU_DOUBT=1
        # the state it was cloned from is in doubt as well: what it took over from there is marked only while it is cloned (_fl_doubt)
        if jq -e '.neu.base as $b | any(.states[]; .state == $b and .doubt)' <<<"$FU_U" >/dev/null; then
            log "  (an unfinished copy and the state it began with are both in doubt - begun anew, compared)"
            files_neu_drop "$FU_DIR" || { files_failed drop "" "an unfinished copy could not be put away"; return 1; }
            ph=""
        fi
    fi
    files_room_again || return 1
    [[ -n "$ph" ]] || files_tight_fits || return 1
    if [[ -n "$ph" ]]; then files_continue || return 1; else files_clone || return 1; fi
    FU_RULES_SUM="$(sha256sum <"$FL_TMP/rules")"; FU_RULES_SUM="${FU_RULES_SUM%% *}"
    if [[ -z "$ph$FU_COMPARE$FU_DOUBT" ]]; then files_clamped_keep || return 1; fi
    # an unfinished copy, or the clone of a state in doubt: what it may not have whole is compared
    if [[ -n "$FU_COMPARE" ]]; then files_verify || return 1; fi
    FL_PHASE=""; files_fits "$ph" || return 1
    # -xsr: the ACLs' second face (XFS shows root each ACL as a trusted.* xattr too) hidden on BOTH sides - with --delete-excluded a plain
    # «-x» counts for the sender only, and rsync takes the ACLs away again from the second night on (seen with 3.5.1)
    # --whole-file: a file that changed is read once and written anew as a whole, in --temp-dir (see the top: how a state is made, a copy cut off)
    FL_RS=( -aHAX --numeric-ids --whole-file "--temp-dir=$FU_PATH/.uso/weg-teil" --sparse --delete --delete-excluded --modify-window=-1 '--filter=-xsr trusted.SGI_ACL_*'
            --from0 "--filter=. $FL_TMP/rules" --no-h --stats )
    files_pass || return 1
    if ! files_read_judge "$FP_RC"; then
        # a pass that also deleted what it did not see, and no state of it: cloning anew is cheaper than copying all of that again
        if [[ -z "$FL_GIVE" && -n "$FU_N" ]] && in_list --ignore-errors "${FL_RS[@]}"; then files_neu_drop "$FU_DIR"; else files_keep; fi
        return 1
    fi
    files_stats || { files_why rsync "" "rsync's statistics could not be read"; files_keep; return 1; }
    cp -f -- "$FL_TMP/out" "$FL_TMP/big"
    files_clamped_find                                                               # first: it reads the copy's own list, and the check below writes over it
    files_clamped_check || { files_keep; return 1; }
    FU_FILES=$((FU_FILES + FU_CLAMP_N)); FU_BYTES=$((FU_BYTES + FU_CLAMP_B))       # taken as they were: rsync did not count them
    files_big
    files_source_again || { files_keep; return 1; }
    if (( ${#FM_FILES[@]} + ${#FM_DIRS[@]} > ${#FU_HOLES[@]} )) && [[ "${SHARE_MOUNTED[$FU_NAME]:-}" != "live" ]]; then files_same || { files_keep; return 1; }; fi
    if (( ${#FM_FILES[@]} + ${#FM_DIRS[@]} + ${#FU_GONE[@]} > 0 )); then files_put_back || { files_keep; return 1; }; fi
    if [[ -n "$FU_COMPARE" ]]; then
        files_job "checking $FU_KEY" _fl_odd_left "$FL_NEU" || { files_failed compare "" "the copy could not be checked"; files_keep; return 1; }
        [[ ! -s "$FL_TMP/out" ]] || { files_why compare "" "something an earlier run left half there was not compared"; files_keep; return 1; }
    fi
    files_suspect || { files_keep; return 1; }
    files_commit && return 0
    files_keep
    return 1
}

# --- Room ------------------------------------------------------------------------------------------------------------------
# FOUR LINES. A copy going on ends below UB_FILES_ROOM. Hardly above that (a sixteenth) the disk is FULL: nothing new is begun. Below twice
# UB_FILES_ROOM it is TIGHT: a unit is begun only when what it needs is known to fit - up to 2.99.11 that was «full» too, and small changes
# of twenty units stayed away for want of room that was there. Below 5 % of its size (at most 50 GB: target_free_low's numbers) it is LOW:
# said once, the copies go on. [general] min_free_gb is the backup place's, not this disk's
# files_full - so little room that nothing new is begun; not to be had: never «full»
files_full_line() { printf '%s' "$(( UB_FILES_ROOM + UB_FILES_ROOM / 16 ))"; }
files_full() { files_free && (( FL_SIZE > 0 && FL_AVAIL < UB_FILES_ROOM + UB_FILES_ROOM / 16 )); }
files_tight() { files_free && (( FL_SIZE > 0 && FL_AVAIL < 2 * UB_FILES_ROOM )); }
# files_tight_fits - on a tight disk, before anything of a unit is written: does what changed since its newest state fit, and the clone of that
# state? The clone is made before files_fits looks, and nobody looks at the room meanwhile. 1: it does not (FU_FAIL no_room; never begun,
# nothing to put away). A first copy and a VM begin with an empty folder: files_fits is early enough for them
files_tight_fits() {
    local n
    [[ -n "$FU_N" ]] && ! files_vm_full && files_tight || return 0
    n="$(jq -r '.states[0].files // 0 | floor' <<<"$FU_U" 2>/dev/null)"; is_uint "$n" || n=0
    if files_need_from "$FU_N"; then
        FU_NEED="$FU_BYTES_FROM"
        if (( FU_BYTES_FROM + n * UB_FILES_CLONE + UB_FILES_ROOM <= FL_AVAIL )); then FU_NEED=""; return 0; fi
        (( FU_BYTES_FROM + UB_FILES_ROOM > FL_AVAIL )) || FU_NEED=$(( FU_BYTES_FROM + n * UB_FILES_CLONE ))      # only the clone's room is missing: that counts too
    else [[ -z "$FL_GIVE" ]] || { files_failed; return 1; }; fi
    log "  (it needs $([[ -n "$FU_NEED" ]] && human "$FU_NEED" || echo "room nobody can tell"), $(human "$FL_AVAIL") are free - not begun)"
    files_why no_room "$FU_NEED" "it does not fit on the disk"
    return 1
}
# files_low - FL_LOW: the line
FL_LOW=0
files_low() {
    FL_LOW=0
    files_free && (( FL_SIZE > 0 )) || return 1
    FL_LOW=$(( FL_SIZE / 100 * UB_TGT_MIN_FREE_PCT ))
    (( FL_LOW <= UB_TGT_MIN_FREE_CAP_GB * 1073741824 )) || FL_LOW=$(( UB_TGT_MIN_FREE_CAP_GB * 1073741824 ))
    (( FL_AVAIL < FL_LOW ))
}
# files_still <files_full|files_low> - the same after something was deleted: XFS gives the room back in the background, asked again as long as it grows
files_still() {
    local i was=-1
    for (( i = 0; i < 60; i++ )); do
        "$1" || return 1
        (( i < 3 || FL_AVAIL > was )) || return 0
        was="$FL_AVAIL"
        sleep 1 7>&- 8>&- 9>&-
    done
    return 0
}
# files_low_say - at the end of a step that got through: the disk is low. Once for each disk (told.json, «low»: {<disk id>: since}), again only after it
# had a tenth more than the line in between
files_low_say() {
    local f="$UB_STATE/target-$FL_ID/told.json" name="${TGT[$FL_ID|name]:-$FL_ID}" old="" new="" gone frozen t="" t2 ask
    [[ -z "$FL_DISK_NEW" ]] || return 0                    # its id isn't on the disk yet
    [[ -f "$f" && ! -L "$f" ]] && old="$(jq -c 'if type == "object" then . else {} end' "$f" 2>/dev/null)"
    [[ -n "$old" ]] || old='{}'
    if files_still files_low; then
        jq -e --arg d "$FL_DISK" '(.low | type) == "object" and .low[$d] != null' <<<"$old" >/dev/null 2>&1 && return 0
        new="$(jq -c --arg d "$FL_DISK" --argjson now "$(date +%s)" '.low = ((.low | if type == "object" then . else {} end) + {($d): $now})' <<<"$old")"
        gone="$(files_old_units)"; frozen="$(files_frozen_units)"; ask="$(files_ask_say)"
        [[ -z "$gone" ]] || t+=" No longer backed up and still on it: $gone."
        [[ -z "$frozen" ]] || t+=" Kept because of a loss nobody confirmed: the older states of $frozen."
        t2="The copies go on; below $(human "$(( 2 * UB_FILES_ROOM ))") only what is known to fit is begun, below $(human "$(files_full_line)") nothing."
        (( FL_AVAIL >= 2 * UB_FILES_ROOM )) || t2="This run's copies are on it; the next run copies only what still fits, unless the states that go by then free room."
        warn_code target_files_low "The USB disk '$name' is getting full: $(human "$FL_AVAIL") of $(human "$FL_SIZE") are free. $t2$ask$t More room: fewer states (its days, weeks and months, its copies of each VM) or a bigger disk (said once)" \
            id="$FL_ID" name="$name" free="$FL_AVAIL" size="$FL_SIZE" full="$(files_full_line)" gone="$gone" frozen="$frozen" ask="${ask:+yes}"
    elif (( FL_LOW > 0 && FL_AVAIL > FL_LOW + FL_LOW / 10 )); then
        new="$(jq -c --arg d "$FL_DISK" 'if (.low | type) == "object" then del(.low[$d]) | if .low == {} then del(.low) else . end else . end' <<<"$old")"
    fi
    [[ -n "$new" && "$new" != "$old" ]] || return 0
    printf '%s\n' "$new" >"$f.$$" 2>/dev/null && mv -fT -- "$f.$$" "$f"
    return 0
}
# A UNIT THAT DOES NOT FIT NEVER STOPS THE ONES BEHIND IT. Its copy ran into the limit (UB_FILES_ROOM): its unfinished copy goes, the room is back,
# the next unit is copied; it is said with its name, what it needs and what is free. Only a disk that is short without it ends the step.
# Written to the limit night after night it would wear the disk out and keep the others waiting for hours: noroom.json remembers it, and it
# is tried again when it needs less, when there is more room, and once a week (what it needs is an upper bound: files_fits)
files_noroom() { local f="$UB_STATE/target-$FL_ID/noroom.json" j=""; [[ -f "$f" && ! -L "$f" ]] && j="$(jq -c 'select(type == "object")' "$f" 2>/dev/null)"; printf '%s' "${j:-{\}}"; }
files_noroom_note() { # [<need> <free>] - the unit at work; nothing given: it fits again
    local f="$UB_STATE/target-$FL_ID/noroom.json" tmp old new
    tmp="$f.$$"; old="$(files_noroom)"
    if (( $# )); then new="$(jq -c --arg d "$FU_DIR" --argjson n "$1" --argjson a "$2" --argjson t "$(date +%s)" '.[$d] = {need: $n, free: $a, at: $t}' <<<"$old")"
    else new="$(jq -c --arg d "$FU_DIR" 'del(.[$d])' <<<"$old")"; fi
    [[ -n "$new" && "$new" != "$old" ]] || return 0
    printf '%s\n' "$new" >"$tmp" 2>/dev/null && mv -fT -- "$tmp" "$f" || rm -f -- "$tmp"
    return 0
}
# files_room_again - 1: it did not fit not long ago, and nothing has changed since
files_room_again() {
    local e need free at now
    e="$(jq -r --arg d "$FU_DIR" '.[$d] | select(type == "object") | [.need, .free, .at] | select(all(.[]; type == "number" and . >= 0 and . < 1e17 and . == floor)) | map(floor) | "\(.[0]) \(.[1]) \(.[2])"' <<<"$(files_noroom)" 2>/dev/null)"
    [[ -n "$e" ]] || return 0
    read -r need free at <<<"$e"
    now="$(date +%s)"
    (( at <= now && now - at < UB_FILES_RETRY )) || return 0
    files_free || { files_failed room "" "its room could not be asked"; return 1; }
    (( FL_AVAIL <= free + free / 10 )) || return 0
    files_need_from "$(files_vm_full || printf '%s' "$FU_N")" || { [[ -z "$FL_GIVE" ]] || { files_failed; return 1; }; return 0; }
    (( FU_BYTES_FROM >= need && FU_BYTES_FROM + UB_FILES_ROOM > FL_AVAIL )) || return 0
    FU_NEED="$FU_BYTES_FROM"
    log "  (it did not fit on $(date -d "@$at" +%Y-%m-%d), and neither needs less nor has more room since - not tried)"
    files_why no_room "$FU_NEED" "it does not fit on the disk"
    return 1
}
# files_need - right after the unit ran into the limit, its sources still there: how much it needs at most (FU_NEED; "": not to be told)
files_need() {
    local was="$FL_GIVE"
    FL_GIVE=""; FL_PHASE=""; FU_NEED=""
    files_need_from "$(files_vm_full || printf '%s' "$FU_N")" && FU_NEED="$FU_BYTES_FROM"
    FL_GIVE="${FL_GIVE:-$was}"
}
# files_no_room - the unit did not fit: its unfinished copy deleted, the room asked again (FL_GIVE empty: the others go on), said. 1: meanwhile
# the disk is gone or does not answer, that is the reason now (FU_FAIL)
files_no_room() {
    local name="${TGT[$FL_ID|name]:-$FL_ID}" t="" need gone frozen older="" ask
    if [[ "$FL_GIVE" == "full" ]]; then
        FL_GIVE=""; files_look "$FU_DIR"; FL_GIVE="${FL_GIVE:-full}"
        if files_unfinished_drop "$FU_DIR"; then FL_GIVE=""; files_look "$FU_DIR"; FL_GIVE="${FL_GIVE:-full}"; fi
        if [[ "$FL_GIVE" == "full" ]]; then FL_GIVE=""; if files_still files_full; then FL_GIVE="${FL_GIVE:-full}"; fi; fi
        [[ -z "$FL_GIVE" || "$FL_GIVE" == "full" ]] || { FU_FAIL=""; files_failed; return 1; }
        [[ -z "$FU_NEED" ]] || files_noroom_note "$FU_NEED" "$FL_AVAIL"
    else files_free; fi
    FU_FAIL="no_room"; FU_FAIL_V="$FU_NEED"; FU_FAIL_T="it does not fit on the disk"
    FL_SAID[$FU_DIR]="$(jq -nc --arg run "$TS" --arg v "$FU_NEED" --argjson free "$FL_AVAIL" '{run: $run, result: "failed", code: "no_room", value: $v, free: $free}')"
    need="how much it needs can't be told"; [[ -z "$FU_NEED" ]] || need="it needs up to $(human "$FU_NEED")"
    [[ -z "$FU_N" ]] || older=" Its older states stay."
    # 2.99.12: on a disk that is tight (or full) anyway it is the disk's matter: one warning for it names them all (files_tight_say,
    # files_full_say), never an error for each of twenty units
    if (( FL_SIZE > 0 && FL_AVAIL < 2 * UB_FILES_ROOM )); then
        FL_TIGHT+="${FL_TIGHT:+, }$FU_DIR"
        log "  $FU_KEY: does not fit on the disk - $need, $(human "$FL_AVAIL") are free, and $(human "$UB_FILES_ROOM") always stay free.$older"
        return 0
    fi
    gone="$(files_old_units)"; frozen="$(files_frozen_units)"; ask="$(files_ask_say)"
    [[ -z "$gone" ]] || t+=" No longer backed up and still on it: $gone."
    [[ -z "$frozen" ]] || t+=" Kept because of a loss nobody confirmed: the older states of $frozen."
    err_code target_files_no_room "Target '$name': $FU_KEY does not fit on the disk - $need, $(human "$FL_AVAIL") are free, and $(human "$UB_FILES_ROOM") always stay free.$older The others are copied as long as there is room.$ask$t Otherwise fewer states (its days, weeks and months, its copies of each VM) or a bigger disk" \
        id="$FL_ID" name="$name" unit="$FU_DIR" need="$FU_NEED" free="$FL_AVAIL" room="$UB_FILES_ROOM" gone="$gone" frozen="$frozen" ask="${ask:+yes}"
    return 0
}
files_frozen_units() { jq -r '[.[] | select(any(.states[]; .frozen)) | .dir] | join(", ")' "$FL_TMP/units.json" 2>/dev/null; }
# files_unfinished_drop [<unit dir>] - the room is short: an unfinished copy goes - of a first one, all there is of its unit, only when there are others
# that need the room. The disk being full must not keep the deleter away
files_unfinished_drop() {
    local dir was="$FL_GIVE" rc=1
    [[ -z "$was" || "$was" == "full" ]] || return 1
    FL_GIVE=""
    while IFS= read -r dir; do
        [[ -n "$dir" ]] || continue
        [[ -z "${1:-}" || "$dir" == "$1" ]] || continue
        files_neu_drop "$dir" && { rc=0; log "  $dir: its unfinished copy deleted - the disk has no room for it, what is complete stays"; }
        [[ -z "$FL_GIVE" ]] || break
    done <<<"$(jq -r --argjson n "$FL_UNITS" '.[] | select(.neu != null and ($n > 1 or (.states | length) > 0)) | .dir' "$FL_TMP/units.json")"
    [[ -n "$FL_GIVE" ]] || FL_GIVE="$was"
    return "$rc"
}
# files_full_say - the disk is full, with what can go: what is no longer backed up, then the frozen states. The office never
# shortens the retention on its own
files_full_say() { # [<units that got no copy in this run>]
    local id="$FL_ID" name="${TGT[$FL_ID|name]:-$FL_ID}" gone frozen t="" missed="${1:-}" ask
    [[ -z "${TGT_DISK[$id|full_said]:-}" ]] || return 0
    TGT_DISK[$id|full_said]=1
    gone="$(files_old_units)"
    frozen="$(files_frozen_units)"
    [[ -z "$gone" ]] || t+=". No longer backed up and still on it: $gone"
    [[ -z "$frozen" ]] || t+=". Kept because of a loss nobody confirmed: the older states of $frozen"
    [[ -z "$missed" ]] || t=". Not copied in this run: $missed$t"
    ask="$(files_ask_say)"
    warn_code target_full "The USB disk '$name' is full ($TGT_FREE_GB GB free, $(human "$UB_FILES_ROOM") always stay free) - nothing more goes there. What is on it stays readable (Mr. Restori)$t.$ask Otherwise fewer states (its days, weeks and months, its copies of each VM) or a bigger disk" \
        id="$id" name="$name" free="$TGT_FREE_GB" mode=files gone="$gone" frozen="$frozen" missed="$missed" room="$UB_FILES_ROOM" ask="${ask:+yes}"
}
# files_tight_say - the disk is nearly full and the step went on: what no longer fitted, in one warning for the disk. 1: nothing to say
FL_TIGHT=""
files_tight_say() {
    local name="${TGT[$FL_ID|name]:-$FL_ID}" gone frozen t="" ask
    [[ -n "$FL_TIGHT" ]] || return 1
    gone="$(files_old_units)"; frozen="$(files_frozen_units)"; ask="$(files_ask_say)"
    [[ -z "$gone" ]] || t+=" No longer backed up and still on it: $gone."
    [[ -z "$frozen" ]] || t+=" Kept because of a loss nobody confirmed: the older states of $frozen."
    warn_code target_files_tight "The USB disk '$name' is nearly full ($(human "$FL_AVAIL") free, $(human "$UB_FILES_ROOM") always stay free). Not copied in this run, it no longer fits: $FL_TIGHT. Its older states stay.$ask$t More room: fewer states (its days, weeks and months, its copies of each VM) or a bigger disk" \
        id="$FL_ID" name="$name" free="$FL_AVAIL" missed="$FL_TIGHT" room="$UB_FILES_ROOM" gone="$gone" frozen="$frozen" ask="${ask:+yes}"
}
# files_configured -> the units (their folders on the disk) settings.ini wants copied, whether there tonight or not: a share whose
# pool sleeps or did not come up is still backed up
files_configured() {
    local s t n f
    [[ -z "${DUMPS_SHARE:-}" ]] || printf 'Shares/%s\n' "$DUMPS_SHARE"
    while IFS= read -r s; do [[ -n "$s" && "$(share_mode "$s")" == "kopia" ]] && printf 'Shares/%s\n' "$s"; done < <(cfg_names share)
    while IFS='|' read -r t n f; do [[ -n "$f" ]] && files_unit_dir "$t" "$n" "$f"; done < <(files_items)
    # 2.97: not on a server whose flash isn't on ZFS - the plan makes an archive of it, and that lies in the backup place
    [[ "${FLASH_MODE:-}" != "snapshot" || "${PLAN_FLASH:-}" == "tar" ]] || printf 'Flash\n'
    return 0
}
# files_whole - 0: every unit settings.ini wants copied got its state in this run, or the user left all of it out. A unit that was not in
# tonight's plan (its pool left asleep, the flash snapshot failed) failed nothing and still has no copy of tonight: no «last copy» then
files_whole() {
    local d
    while IFS= read -r d; do
        [[ -n "$d" ]] || continue
        case "$(jq -r '.result // ""' <<<"${FL_SAID[$d]:-null}" 2>/dev/null)" in ok|left_out) ;; *) return 1 ;; esac
    done <<<"$(files_configured)"
    return 0
}
files_unit_dir() { case "$1" in share) printf 'Shares/%s\n' "$2" ;; app) printf 'Apps/%s\n' "$3" ;; vm) printf 'VMs/%s\n' "$3" ;; flash) printf 'Flash\n' ;; esac; }
# files_names -> lines «folder<TAB>name»: what the apps and VMs backed up now are called (a share is its folder's name, the flash has none)
files_names() { local t n f; while IFS='|' read -r t n f; do [[ -z "$f" ]] || printf '%s\t%s\n' "$(files_unit_dir "$t" "$n" "$f")" "$n"; done < <(files_items); }
# files_items -> kopia_items' lines «kind|name|folder» with the folder each has on the open disk. An app or a VM keeps the folder whose states (its first
# copy still unfinished: that one) carry its name, whoever else was added or taken away since: kopia_items gives the folder to the first of two names that
# come out the same, so «Win 11» beside «Win_11» would take it, and all states of the older one would count as a renamed VM's (review F6b). Who has none
# gets the next free one: the name made safe, else with the suffix. Kopia's sources and the packages keep kopia_items' names
files_items() {
    local t n f k i
    local -A on=() own=() taken=()
    while IFS='|' read -r t n f; do [[ -z "$f" ]] || on["$t|$n"]=1; done < <(kopia_items)
    while IFS=$'\t' read -r t f n; do
        [[ -n "$n" && -n "${on["$t|$n"]:-}" ]] && { own["$t|$n"]="$f"; taken["$t|$f"]=1; }
    done < <(jq -r '[.[] | select(.kind == "app" or .kind == "vm") | {kind, f: (.dir | split("/")[1]), n: (.name // .neu.name), t: (.states[0].source_time // 0)}
        | select(.n | type == "string" and length > 0 and (test("[\u0000-\u001f\u007f]") | not))] | sort_by(.t)[] | "\(.kind)\t\(.f)\t\(.n)"' "$FL_TMP/units.json" 2>/dev/null)
    while IFS='|' read -r t n f; do
        [[ -n "$f" ]] || continue
        f="${own["$t|$n"]:-}"
        if [[ -z "$f" ]]; then
            k="$(pkg_folder "$n")"; f="$k"
            for i in 6 12 32; do [[ -n "${taken["$t|$f"]:-}" ]] || break; f="$k-$(printf '%s' "$n" | md5sum | cut -c1-$i)"; done
            taken["$t|$f"]=1
        fi
        printf '%s|%s|%s\n' "$t" "$n" "$f"
    done < <(kopia_items)
    return 0
}
# former: the name in a unit's states when ALL of them carry another one than the app or VM that is backed up into this folder now (a VM
# «Win 11» renamed to «Win_11», files_unit's other_name): it gets no new state while they are there. null: none, the folder's own, or a name
# that is itself backed up now - its states are nobody's earlier ones
# shellcheck disable=SC2016   # jq's
UB_FILES_FORMER='def former($names): .dir as $d | [$names | split("\n")[] | split("\t") | select(length == 2)] as $l | [$l[] | select(.[0] == $d)] as $n | [.states[].unit.name] as $had
    | [$l[] | select((.[0] | split("/")[0]) == ($d | split("/")[0])) | .[1]] as $now
    | if ($n | length) == 1 and ($had | length) > 0 and all($had[]; . as $x | any($now[]; . == $x) | not) then $had[0] else null end; '
files_old_units() { # -> «Shares/Alt, Apps/weg»: units with states on the disk that nobody copies any more
    jq -r --arg c "$(files_configured)" '($c | split("\n")) as $c | [.[] | select((.states | length) > 0) | .dir | select(. as $d | any($c[]; . == $d) | not)] | join(", ")' "$FL_TMP/units.json" 2>/dev/null
}

# --- What the pages read while the disk lies in a drawer --------------------------------------------------------------------
# state/target-<id>/states.json {v: 1, id, fs_uuid, folder, server_id, run, time, size, free, keep, keep_vms, units: [...], odd, others: [folders of other servers], oldest: {unit, time},
# left: [units the user left out altogether, also one without a state: nobody waits for a copy of it, so it is never the oldest] (2.97),
# started: when the run that wrote it began (2.98)};
# a unit: dir, kind, name, place, current (still backed up), former (files_former), newest, confirmed, states (newest first: state, seq, run, finished,
# source_time, files, bytes, missed (number), vanished, live, suspect, open, frozen, doubt (its trusted runs not: files_session_open)), missed and (2.97) parts (the newest state's, in full),
# (2.99.6) per state full (a VM's full copy) and room (what it takes on the disk, null: not known), per unit big (files_big, the newest state's),
# unclear (dated folders without a valid record: never used, offered or deleted), unfinished {since, tries}, last {run, result: ok|held|failed|left_out, code, value}:
# what became of it in the last run that reached it (its «run») - one that ended before its turn (the disk full or pulled), left its pool asleep or only
# deleted something (target_forget) says nothing about it, and «That's intended…» goes by it (files_meant_say). Not for a unit nobody copies any more
files_states_write() {
    local d="$UB_STATE/target-$FL_ID" tmp k said="" others="[]" was="" since s empty="[]" begun="[]"
    [[ -s "$FL_TMP/units.json" ]] || return 0
    tmp="$d/.states.json.$$"
    # 2.98 (review F5): what an earlier run said of a unit this run gave no word on is carried over - a «left out» only while its reason can
    # still hold: neither settings.ini (a share set to off, a VM to off, the folder named) nor a «That's intended…» changed since that run
    # began. Else nobody knows, and it counts again (a night that copies nothing must not make the oldest copy look newer than it is)
    # 2.99 (review F5b): a share's «left out» (empty when it was set up, and still) only while nothing of it is anywhere still - once it holds
    # files nobody has a copy of them. Known only after this run's inventory: without one, no share is carried
    since="$(stat -c %Y -- "$UB_SETTINGS" "$UB_FILES_MEANT" 2>/dev/null | sort -n | tail -n 1)"; is_uint "$since" || since=0
    if (( ${#INV_SHARES[@]} > 0 )); then
        empty="$(while IFS= read -r s; do [[ -n "$s" ]] && files_nowhere "$s" && printf '%s\n' "$s"; done < <(cfg_names share) | jq -Rsc 'split("\n") | map(select(length > 0))')"
    fi
    [[ -f "$d/states.json" && ! -L "$d/states.json" ]] && was="$(jq -c --arg uuid "${TGT[$FL_ID|fs_uuid]:-}" --arg folder "${TGT[$FL_ID|folder]:-}" --argjson since "$since" --argjson empty "${empty:-[]}" '
        select(type == "object" and .v == 1 and .fs_uuid == $uuid and .folder == $folder)
        | ((.started | type) == "number" and .started > $since) as $holds
        | def still: $holds and ((startswith("Shares/") | not) or (ltrimstr("Shares/") as $s | any($empty[]; . == $s)));
        [(.left[]? | strings | select(still) | {key: ., value: {result: "left_out"}}),
           (.units[]? | select(type == "object" and (.dir | type) == "string" and (.last | type) == "object" and (.last.result != "left_out" or (.dir | still))) | {key: .dir, value: .last})] | from_entries' "$d/states.json" 2>/dev/null)"
    said="$(for k in "${!FL_SAID[@]}"; do jq -nc --arg k "$k" --argjson v "${FL_SAID[$k]}" '{key: $k, value: $v}'; done | jq -sc from_entries)"
    (( ${#FL_BEGUN[@]} == 0 )) || begun="$(printf '%s\n' "${FL_BEGUN[@]}" | jq -sc .)"
    [[ -s "$FL_TMP/others" ]] && others="$(jq -nRc '[inputs | select(length > 0)]' "$FL_TMP/others")"
    if jq -c --arg id "$FL_ID" --arg uuid "${TGT[$FL_ID|fs_uuid]:-}" --arg folder "${TGT[$FL_ID|folder]:-}" --arg server "$FL_SERVER" --arg run "$TS" --argjson time "$(date +%s)" \
            --argjson size "$FL_SIZE" --argjson free "$FL_AVAIL" --arg keep "${TGT[$FL_ID|keep]:-$UB_TGT_KEEP}" --argjson keep_vms "${TGT[$FL_ID|keep_vms]:-$UB_TGT_KEEP_VMS}" --arg conf "$(files_configured)" \
            --argjson said "${said:-{\}}" --argjson was "${was:-{\}}" --argjson started "${STARTED_AT:-0}" --argjson odd "$(cat "$FL_TMP/odd" 2>/dev/null || echo 0)" --argjson others "$others" --argjson begun "${begun:-[]}" --arg names "$(files_names)" --argjson trusted "${FL_TRUSTED:-[]}" "$UB_FILES_FORMER"'
        ($conf | split("\n")) as $c
        | [$c[] | select(length > 0) | . as $d | select(($said[$d] // $was[$d] // {} | .result) == "left_out")] as $left
        | . as $read | ([.[] | . as $x | if .neu == null and (.states | length) == 0 then ([$begun[] | select(.dir == $x.dir)][0] // $x) else $x end] + [$begun[] | select(.dir as $d | any($read[]; .dir == $d) | not)])
        | . as $u | ([($c - $left)[] | select(length > 0) | . as $d | {unit: $d, time: ([$u[] | select(.dir == $d) | .states[0].source_time // 0][0] // 0)}] | sort_by(.time, .unit) | .[0]) as $oldest
        | {v: 1, id: $id, fs_uuid: $uuid, folder: $folder, server_id: $server, run: $run, started: $started, time: $time, size: $size, free: $free, keep: $keep, keep_vms: $keep_vms, odd: $odd, others: $others, oldest: $oldest, left: $left,
           units: [.[] | .dir as $d | {dir, kind, name, place, current: any($c[]; . == $d), former: former($names), newest, confirmed, missed: (.states[0].missed // []), hidden: (.states[0].hidden // []), parts: (.states[0].parts // []), big: (.states[0].big // []), unclear,
               unfinished: (if .neu == null then null else {since: .neu.started, tries: .neu.tries} end), last: ($said[$d] // (if any($c[]; . == $d) and ($was[$d].code == "other_name" and (.states | length) == 0 | not) then $was[$d] else null end)),
               states: [.states[] | {state, seq, run, finished, source_time, files, bytes, missed: (.missed | length), hidden: (.hidden // [] | length), vanished, live, suspect, open, frozen,
                   doubt: (.doubt and (.run as $r | any($trusted[]; . == $r) | not)), full: (.full == true), room: (.room // null)}]}]}' \
            "$FL_TMP/units.json" >"$tmp" 2>>"${LOG_FILE:-/dev/null}" && [[ -s "$tmp" ]]; then
        chmod 600 "$tmp"; mv -fT -- "$tmp" "$d/states.json"
        TGT_DISK[$FL_ID|oldest]="$(jq -r '.oldest | select(type == "object") | "\(.time | floor) \(.unit)"' "$d/states.json" 2>/dev/null)"
    else
        rm -f "$tmp"; log "  (the list of what is on the disk could not be written)"
    fi
    return 0
}
# files_confirm_read -> FL_CONFIRM: state/target-<id>/confirm.json {v: 1, units: {<unit>: <seq>}} - the office writes it on «that is right»: every
# loss up to that state of the unit. The engine never writes it, and never a «confirmed» into an old record: the unit's next one carries it
files_confirm_read() {
    local f="$UB_STATE/target-$FL_ID/confirm.json"
    FL_CONFIRM=""
    [[ -f "$f" && ! -L "$f" ]] && FL_CONFIRM="$(jq -c 'select(type == "object" and .v == 1 and (.units | type) == "object") | .units' "$f" 2>/dev/null)"
    [[ -n "$FL_CONFIRM" ]] || FL_CONFIRM='{}'
}
# files_suspects_say - every open loss, on its first night and then once a week (told.json {<unit>: {seq, at}}; its «low» is files_low_say's)
files_suspects_say() {
    local f="$UB_STATE/target-$FL_ID/told.json" old='{}' now new='{}' dir seq state was of nf ob nb n line name="${TGT[$FL_ID|name]:-$FL_ID}"
    now="$(date +%s)"
    [[ -f "$f" && ! -L "$f" ]] && old="$(jq -c 'if type == "object" then . else {} end' "$f" 2>/dev/null)"
    [[ -n "$old" ]] || old='{}'
    new="$(jq -c '{low} | select(.low != null) // {}' <<<"$old")"
    while IFS= read -r line; do
        [[ -n "$line" ]] || continue
        IFS=$'\t' read -r seq state was of nf ob nb n dir <<<"$line"
        if jq -e --arg d "$dir" --argjson s "$seq" --argjson now "$now" --argjson lim "$UB_FILES_TELL" '.[$d] | type == "object" and .seq == $s and .at <= $now and $now - .at < $lim' <<<"$old" >/dev/null 2>&1; then
            new="$(jq -c --arg d "$dir" --argjson o "$old" '.[$d] = $o[$d]' <<<"$new")"; continue
        fi
        new="$(jq -c --arg d "$dir" --argjson s "$seq" --argjson now "$now" '.[$d] = {seq: $s, at: $now}' <<<"$new")"
        warn_code target_files_suspect "Target '$name': less of $dir than before - $of files ($(human "$ob")) in the state $was, $nf ($(human "$nb")) in the state $state. The $n state(s) from before its first loss are kept until you say that this is right (Mr. Backupsy) - newer ones are thinned out by the retention as ever (of several states of one day, at most the newest stays)" \
            id="$FL_ID" name="$name" unit="$dir" state="$state" was="$was" files_before="$of" files="$nf" bytes_before="$ob" bytes="$nb" frozen="$n"
    done <<<"$(jq -r '# what the record on the disk says of the loss: a state name and whole numbers, anything else counts as absent
        def two($k): (.suspect[$k] | if type == "array" then .[0:2] else [] end) | [.[0], .[1]] | map(if type == "number" and . >= 0 and . < 1e15 then floor else 0 end);
        .[] | .dir as $d | ([.states[] | select(.frozen)] | length) as $n | [.states[] | select(.open)][0] // empty
        | (.suspect.against | if type == "string" and test("^[0-9]{4}-[0-9]{2}-[0-9]{2}_[0-9]{4}$") then . else "-" end) as $was | two("files") as $f | two("bytes") as $b
        | "\(.seq)\t\(.state)\t\($was)\t\($f[0])\t\($f[1])\t\($b[0])\t\($b[1])\t\($n)\t\($d)"' "$FL_TMP/units.json")"
    if [[ "$new" != "$old" ]]; then printf '%s\n' "$new" >"$f.$$" 2>/dev/null && mv -fT -- "$f.$$" "$f"; fi
    return 0
}

# --- The word on the disk ---------------------------------------------------------------------------------------------------
files_readme() {
    local host folder="${TGT[$FL_ID|folder]}" others="" de="" en=""
    host="$(ub_host_name)"
    # the folders of other servers on this disk (one taken over beside): named, else they look like nobody's
    others="$(paste -sd , -- "$FL_TMP/others" 2>/dev/null)"; others="${others//,/, }"
    [[ -z "$others" ]] || { de=$'\n'"* Auch von anderen Servern liegen Kopien hier, gleich aufgebaut, in: $others"
                            en=$'\n'"* Copies of other servers lie here too, built the same way, in: $others"; }
    cat <<END
DEUTSCH (English below)
=======================

Diese Disk gehoert zum Unraid-Server "$host". Das Plugin "Unraid Secretary
Office" legt hier seine unverschluesselten Kopien ab.

* Jeder, der diese Disk hat, kann alles darauf lesen. Bewahre sie entsprechend auf.
* Schreibe, aendere und loesche hier nichts. Kopiere heraus, was du brauchst.
* Jeder Ordner mit einem Datum (2026-12-07_0300) ist ein vollstaendiger Stand
  dieser Nacht. Die Ordner ".uso" und die Dateien ".uso-..." gehoeren dem Plugin;
  was in ".uso" "neu" heisst, ist noch nicht fertig.
* "$UB_FILES_RESERVE" (16 MB) enthaelt nichts: es haelt etwas Platz frei, damit das
  Plugin auch auf einer ganz vollen Disk noch alte Staende loeschen kann. Fehlt es,
  wird es wieder angelegt.$de
* Was in einem Stand nicht gelesen werden konnte, steht in seiner Datei
  .uso/<Datum>.json unter "missed"; "live" nennt, was waehrend des Kopierens in
  Gebrauch war.

Was wo liegt
------------
  $folder/Shares/<Share>/<Datum>/     der Share, wie unter /mnt/user/<Share>
  $folder/Apps/<App>/<Datum>/         eine App: ihre Ordner nach Shares und ihr Paket
  $folder/VMs/<VM>/<Datum>/           eine VM: ihre Disks nach Shares und ihr Paket
  $folder/Flash/<Datum>/              der Inhalt des Boot-Sticks (nicht auf jedem Server)
Das PAKET einer App oder VM enthaelt, was man zum Wiedereinrichten braucht
(Vorlagen, Datenbank-Sicherungen, VM-Definition). Alle Pakete liegen auch im
Share mit dem Sicherungsplatz:
  $folder/Shares/$DUMPS_SHARE/<Datum>/$(dumps_rel)/apps/<App>/
  $folder/Shares/$DUMPS_SHARE/<Datum>/$(dumps_rel)/vms/<VM>/
  $folder/Shares/$DUMPS_SHARE/<Datum>/$(dumps_rel)/server/     Einstellungen des Servers
  $folder/Shares/$DUMPS_SHARE/<Datum>/$(dumps_rel)/flash/      der Boot-Stick als Archiv

Am einfachsten: das Plugin auf einem Unraid-Server installieren, die Disk
anstecken und Mr. Restori fragen. Von Hand geht es so:

1. Die Disk einhaengen (nur lesend)
   Im Terminal von Unraid (oder eines anderen Linux), als root:
     lsblk -o NAME,SIZE,FSTYPE,LABEL          welche Partition ist es? (xfs)
     mkdir -p /mnt/disks/uso
     mount -t xfs -o ro,nosymfollow /dev/sdX1 /mnt/disks/uso
     cd "/mnt/disks/uso/$folder"
   Am Schluss: cd / && umount /mnt/disks/uso

2. Einen Share zurueckholen
   Den Share in Unraid anlegen (Reiter "Shares"). Nimmt Unraid den Namen nicht an
   (Leerzeichen, Umlaute): mkdir "/mnt/<Pool>/<Share>". Dann den Inhalt kopieren:
     rsync -aHAX --sparse --numeric-ids --info=progress2 \\
       "Shares/Fotos/2026-12-07_0300/" "\$(realpath "/mnt/user/Fotos")/"
   Der Schraegstrich am Ende beider Pfade gehoert dazu. Meldet rsync, dass das Ziel
   keine ACLs kennt, das grosse A weglassen (-aHX).
   Nur eine Datei:
     cp -a "Shares/Fotos/2026-12-07_0300/<Datei>" "/mnt/user/Fotos/"
   Ordner von Apps und VMs mit eigenem Stand fehlen im Share: sie liegen unter Apps/
   und VMs/.

3. Eine App zurueckholen (Container aus Unraids Docker-Seite)
   a) Docker laufen lassen, aber die App noch nicht einrichten.
   b) Ihre Ordner zurueck, jeder an seinen alten Platz:
        rsync -aHAX --sparse --numeric-ids "Apps/<App>/<Datum>/appdata/<App>/" \\
          "\$(realpath /mnt/user/appdata)/<App>/"
      Hat die App keinen Ordner unter Apps/: ihre Ordner liegen im Stand des Shares
      (Shares/appdata/<Datum>/<App>/).
   c) Ihre Vorlage zurueck. Das Paket liegt unter
        Apps/<App>/<Datum>/$DUMPS_SHARE/$(dumps_rel)/apps/<App>/
      oder im Sicherungsplatz (oben). Daraus:
        cp <Paket>/my-<Name>.xml /boot/config/plugins/dockerMan/templates-user/
   d) Docker > Add Container > unter "Template" die Vorlage waehlen > Pfade pruefen > Apply.
      Nennt die Vorlage einen Pfad wie /mnt/<Pool>/..., den es auf diesem Server nicht
      gibt: /mnt/user/... daraus machen, sonst schreibt die App ins RAM.

4. Die Datenbank einer App
   Meist genuegt ihr Ordner (3b). Startet die Datenbank damit nicht, hilft ihre
   Sicherung im Paket, Ordner db/ (MariaDB: eine Datei pro Datenbank):
   a) Den Container stoppen, den Ordner der Datenbank umbenennen, den Container starten:
      er legt eine leere Datenbank an. Warten, bis in seinem Log "ready for connections"
      (PostgreSQL: "ready to accept connections") steht und nichts mehr dazukommt.
   b) Einspielen, je nach Art:
        MariaDB/MySQL: zcat <Paket>/db/<Datei>.sql.gz | docker exec -i <Container> \\
                         sh -c 'exec \$(command -v mariadb || command -v mysql) -uroot -p"\${MARIADB_ROOT_PASSWORD:-\$MYSQL_ROOT_PASSWORD}"'
        PostgreSQL:    zcat <Paket>/db/<Datei>.sql.gz | docker exec -i <Container> \\
                         sh -c 'exec psql -U "\${POSTGRES_USER:-postgres}" -d postgres'
        MongoDB:       docker exec -i <Container> mongorestore --drop --archive --gzip \\
                         <<Paket>/db/<Datei>.archive.gz     (mit Anmeldung: -u und -p dazu)
      PostgreSQL meldet dabei ERROR, wenn es eine Rolle schon gibt: das ist harmlos.
   c) MariaDB/MySQL: die Benutzer sind nicht in der Sicherung. Den der App legt der
      Container meist selbst an. Meldet die App "Access denied":
        docker exec -it <Container> mariadb -uroot -p          (bei MySQL: mysql)
        CREATE USER '<Benutzer>'@'%' IDENTIFIED BY '<Passwort>';
        GRANT ALL ON <Datenbank>.* TO '<Benutzer>'@'%';
      Benutzer und Passwort stehen in den Einstellungen der App.
   d) Die App neu starten.

5. Ein Stack (Docker Compose)
   a) Seine Ordner zurueck wie in 3b.
   b) Sein Projekt liegt im Paket: compose/ (der Ordner des Compose-Managers) und
      compose-files/ (Dateien, die anderswo lagen). Compose-Manager-Plugin installieren und
        rsync -a "<Paket>/compose/" "/boot/config/plugins/compose.manager/projects/<Stack>/"
      Unraid selbst kennt "docker compose" nicht. Wo es das gibt: compose/ samt der
      versteckten .env in einen Ordner auf einer Disk kopieren (nicht /root, nicht /tmp: das
      ist RAM) und dort
        docker compose up -d
   c) Pfade in der Compose-Datei und in .env pruefen, dann starten.

6. Eine VM
   Zuerst Settings > VM Manager > Enable VMs: Yes > Apply. Erst dann gibt es den Share
   domains und /etc/libvirt.
   a) Ihre Disks zurueck, jede an ihren alten Platz:
        rsync -aHAX --sparse --numeric-ids "VMs/<VM>/<Datum>/domains/<VM>/" \\
          "\$(realpath /mnt/user/domains)/<VM>/"
      Hat die VM keinen Ordner unter VMs/: Shares/domains/<Datum>/<VM>/.
   b) Ihre Definition liegt im Paket
        VMs/<VM>/<Datum>/$DUMPS_SHARE/$(dumps_rel)/vms/<VM>/
      nvram/ (UEFI) und tpm/ gehoeren dazu, falls es sie gibt. Zuerst diese:
        cp -a <Paket>/nvram/* /etc/libvirt/qemu/nvram/
        mkdir -p /etc/libvirt/qemu/swtpm/tpm-states
        cp -a <Paket>/tpm/. /etc/libvirt/qemu/swtpm/tpm-states/
   c) In <VM>.xml die Pfade der Disks pruefen (source file=...), dann
        virsh define <Paket>/<VM>.xml
      und die VM auf der Seite "VMs" starten. Fehlt auf dem neuen Server ein durchgereichtes
      Geraet, die VM zuerst bearbeiten und es abwaehlen.

ENGLISH
=======

This disk belongs to the Unraid server "$host". The plugin "Unraid Secretary
Office" keeps its unencrypted copies here.

* Everybody who has this disk can read everything on it. Keep it accordingly.
* Never write, change or delete anything here. Copy out what you need.
* Every folder with a date (2026-12-07_0300) is one complete state of that night.
  The folders ".uso" and the files ".uso-..." are the plugin's; what is called "neu"
  in them is not finished.
* "$UB_FILES_RESERVE" (16 MB) holds nothing: it keeps a little room free, so that the
  plugin can still delete old states on a disk that is completely full. When it is
  missing, it is made again.$en
* What could not be read for a state is listed in its file .uso/<date>.json under
  "missed"; "live" names what was in use while it was copied.

What lies where
---------------
  $folder/Shares/<share>/<date>/     the share, as under /mnt/user/<share>
  $folder/Apps/<app>/<date>/         an app: its folders by share, and its package
  $folder/VMs/<vm>/<date>/           a VM: its disks by share, and its package
  $folder/Flash/<date>/              the content of the boot stick (not on every server)
The PACKAGE of an app or a VM holds what is needed to set it up again (templates,
database dumps, the VM's definition). All packages also lie in the share with the
backup place:
  $folder/Shares/$DUMPS_SHARE/<date>/$(dumps_rel)/apps/<app>/
  $folder/Shares/$DUMPS_SHARE/<date>/$(dumps_rel)/vms/<vm>/
  $folder/Shares/$DUMPS_SHARE/<date>/$(dumps_rel)/server/     the server's settings
  $folder/Shares/$DUMPS_SHARE/<date>/$(dumps_rel)/flash/      the boot stick as an archive

The easiest way: install the plugin on an Unraid server, plug the disk in and ask
Mr. Restori. By hand:

1. Mount the disk (read only)
   In Unraid's terminal (or on any other Linux), as root:
     lsblk -o NAME,SIZE,FSTYPE,LABEL          which partition is it? (xfs)
     mkdir -p /mnt/disks/uso
     mount -t xfs -o ro,nosymfollow /dev/sdX1 /mnt/disks/uso
     cd "/mnt/disks/uso/$folder"
   At the end: cd / && umount /mnt/disks/uso

2. Bring back a share
   Create the share in Unraid (tab "Shares"). If Unraid does not take its name (spaces,
   umlauts): mkdir "/mnt/<pool>/<share>". Then copy its content:
     rsync -aHAX --sparse --numeric-ids --info=progress2 \\
       "Shares/Photos/2026-12-07_0300/" "\$(realpath "/mnt/user/Photos")/"
   The slash at the end of both paths matters. If rsync says that the target knows no
   ACLs, leave out the capital A (-aHX).
   One file only:
     cp -a "Shares/Photos/2026-12-07_0300/<file>" "/mnt/user/Photos/"
   Folders of apps and VMs with states of their own are not in the share: they lie under
   Apps/ and VMs/.

3. Bring back an app (a container of Unraid's Docker page)
   a) Docker runs, the app is not set up yet.
   b) Its folders back, each to its old place:
        rsync -aHAX --sparse --numeric-ids "Apps/<app>/<date>/appdata/<app>/" \\
          "\$(realpath /mnt/user/appdata)/<app>/"
      No folder of the app under Apps/: its folders lie in the share's state
      (Shares/appdata/<date>/<app>/).
   c) Its template back. The package lies in
        Apps/<app>/<date>/$DUMPS_SHARE/$(dumps_rel)/apps/<app>/
      or in the backup place (above). From it:
        cp <package>/my-<name>.xml /boot/config/plugins/dockerMan/templates-user/
   d) Docker > Add Container > choose the template under "Template" > check the paths > Apply.
      A path like /mnt/<pool>/... that does not exist on this server: make it
      /mnt/user/..., or the app writes into RAM.

4. An app's database
   Mostly its folder is enough (3b). If the database does not start with it, its dump in
   the package helps, folder db/ (MariaDB: one file per database):
   a) Stop the container, rename the database's folder, start the container: it makes an
      empty database. Wait until its log says "ready for connections" (PostgreSQL: "ready
      to accept connections") and nothing more is added.
   b) Play the dump in, by kind:
        MariaDB/MySQL: zcat <package>/db/<file>.sql.gz | docker exec -i <container> \\
                         sh -c 'exec \$(command -v mariadb || command -v mysql) -uroot -p"\${MARIADB_ROOT_PASSWORD:-\$MYSQL_ROOT_PASSWORD}"'
        PostgreSQL:    zcat <package>/db/<file>.sql.gz | docker exec -i <container> \\
                         sh -c 'exec psql -U "\${POSTGRES_USER:-postgres}" -d postgres'
        MongoDB:       docker exec -i <container> mongorestore --drop --archive --gzip \\
                         <<package>/db/<file>.archive.gz     (with a login: add -u and -p)
      PostgreSQL says ERROR when a role is there already: that does no harm.
   c) MariaDB/MySQL: the users are not in the dump. The container mostly makes the app's
      itself. If the app says "Access denied":
        docker exec -it <container> mariadb -uroot -p          (with MySQL: mysql)
        CREATE USER '<user>'@'%' IDENTIFIED BY '<password>';
        GRANT ALL ON <database>.* TO '<user>'@'%';
      User and password are in the app's settings.
   d) Restart the app.

5. A stack (Docker Compose)
   a) Its folders back as in 3b.
   b) Its project lies in the package: compose/ (the Compose Manager's folder) and
      compose-files/ (files that lay elsewhere). Install the Compose Manager plugin and
        rsync -a "<package>/compose/" "/boot/config/plugins/compose.manager/projects/<stack>/"
      Unraid itself has no "docker compose". Where there is one: copy compose/ with its
      hidden .env into a folder on a disk (not /root, not /tmp: that is RAM) and there
        docker compose up -d
   c) Check the paths in the compose file and in .env, then start it.

6. A VM
   First Settings > VM Manager > Enable VMs: Yes > Apply. Only then are there the share
   domains and /etc/libvirt.
   a) Its disks back, each to its old place:
        rsync -aHAX --sparse --numeric-ids "VMs/<vm>/<date>/domains/<vm>/" \\
          "\$(realpath /mnt/user/domains)/<vm>/"
      No folder of the VM under VMs/: Shares/domains/<date>/<vm>/.
   b) Its definition lies in the package
        VMs/<vm>/<date>/$DUMPS_SHARE/$(dumps_rel)/vms/<vm>/
      nvram/ (UEFI) and tpm/ belong to it, where they exist. These first:
        cp -a <package>/nvram/* /etc/libvirt/qemu/nvram/
        mkdir -p /etc/libvirt/qemu/swtpm/tpm-states
        cp -a <package>/tpm/. /etc/libvirt/qemu/swtpm/tpm-states/
   c) Check the disks' paths in <vm>.xml (source file=...), then
        virsh define <package>/<vm>.xml
      and start the VM on the page "VMs". If a passed-through device is missing on the new
      server, edit the VM first and take it out.
END
}
_fl_readme() { [[ -f "$2" && ! -L "$2" ]] && cmp -s -- "$1" "$2" && return 0; [[ ! -d "$2" || -L "$2" ]] && _fl_put "$1" "$2"; }
# _fl_reflink <folder> - can this filesystem clone? Asked before the first copy: without it the second night could make no state
_fl_reflink() {
    local a="$1/.uso-reflink.$$" rc
    rm -f -- "$a" "$a.2"; head -c 4096 /dev/zero >"$a" && cp --reflink=always -- "$a" "$a.2"; rc=$?
    rm -f -- "$a" "$a.2"
    return "$rc"
}
# _fl_facts <mount> <our folder> <outputs: marker, others> - the marker's text, and the folders of other servers (a disk taken over)
_fl_facts() {
    local d b
    head -c 4096 -- "$1/$UB_TGT_MARKER" >"$3" || return 1
    : >"$4"
    if [[ -n "${5:-}" ]]; then         # the runs that ended cleanly (files_ended_note): a plain file of its own or nothing
        : >"$5"; rm -f -- "$5.unread"
        # not to be read (a bad sector right there): no note - it only says what is said of a state, never a reason to refuse the disk
        # (round 6, review 5 K3); the next clean end writes it anew
        if [[ -f "$1/$2/$UB_FILES_ENDED" && ! -L "$1/$2/$UB_FILES_ENDED" && ! -L "$1/$2" ]] && ! head -c 262144 -- "$1/$2/$UB_FILES_ENDED" >"$5"; then
            : >"$5"; : >"$5.unread"
        fi
    fi
    for d in "$1"/*/; do
        d="${d%/}"; b="${d##*/}"
        [[ -d "$d" && ! -L "$d" && "$b" != "$2" && "$b" =~ $UB_TGT_FOLDER_RE ]] || continue
        [[ -d "$d/Shares" || -d "$d/Apps" || -d "$d/VMs" || -d "$d/Flash" ]] && printf '%s\n' "$b" >>"$4"
    done
    return 0
}

# --- One unit with its result -----------------------------------------------------------------------------------------------
files_unit() { # files_unit <kind> <name> <folder> - 0: a new state. 1: none. 2: none, and none wanted - the user left out all of it
    local t0 t1 res n name="${TGT[$FL_ID|name]:-$FL_ID}" old
    FU_KIND="$1"; FU_NAME="$2"
    case "$1" in share) FU_KEY="$2" ;; flash) FU_KEY="flash" ;; *) FU_KEY="$1:$2" ;; esac
    FU_DIR="$(files_unit_dir "$1" "$2" "$3")"; FU_PATH="$FL_ROOT/$FU_DIR"; FL_NEU="$FU_PATH/.uso/neu"; FL_PHASE=""
    FU_PLACE=false; [[ "$1" == "share" && "$2" == "${DUMPS_SHARE:-}" ]] && FU_PLACE=true
    FU_HELD=""; FU_HELD_V=""; FU_HELD_T=""; FU_HELD_SAID=""; FU_FAIL=""; FU_FAIL_V=""; FU_FAIL_T=""; FU_STATE=""; FU_COMPARE=""; FU_LEFT=""; FU_LEFT_T=""
    FU_MISSED='[]'; FU_VANISHED=0; FU_SUSPECT=null; FU_FILES=0; FU_BYTES=0; FU_NEED=""; FU_BIG='[]'; FU_ROOM=null; FM_FILES=(); FM_DIRS=(); FU_GONE=(); FU_HOLES=(); FU_HIDDEN=(); FU_CLAMP_KEPT='[]'; FU_CLAMP_NEW='[]'; FU_CLAMP_N=0; FU_CLAMP_B=0; FU_RULES_SUM=""
    array_stop_check "before $name: $FU_KEY"
    t0="$(date +%s)"
    ST_TGT_ID="$FL_ID"; ST_TGT_CUR="$FU_KEY"; ST_TGT_CUR_T="$t0"; status_write
    log "$name: $FU_KEY ..."
    FU_U="$(files_unit_json "$FU_DIR")"
    [[ -n "$FU_U" ]] || FU_U="$(jq -nc --argjson c "$FL_CONFIRM" --arg d "$FU_DIR" '{states: [], newest: null, good: null, next: 1, neu: null, odd: [], confirmed: 0}')"
    FU_N="$(jq -r '.newest // ""' <<<"$FU_U")"; FU_NJ="$(jq -c '.states[0] // null' <<<"$FU_U")"; FU_SEQ="$(jq -r .next <<<"$FU_U")"
    old="$(jq -r '.states[0].unit.name // ""' <<<"$FU_U")"
    FU_SOURCE_T="$t0"; [[ "$1" == "share" && "${SHARE_MOUNTED[$2]:-}" == "live" ]] || FU_SOURCE_T="${SNAPS_AT:-$t0}"
    if [[ -n "${FL_ODD[$FU_DIR]:-}" || "$(jq -r 'any(.odd[]; . == "neu" or . == ".uso")' <<<"$FU_U")" == "true" ]]; then
        files_hold odd "$FU_DIR" "its folder on the disk holds something the office did not make (a link, or another filesystem)"; res=1
    elif [[ -n "$old" && "$old" != "$FU_NAME" ]]; then
        files_hold other_name "$old" "its folder on the disk holds the states of '$old' - delete those first (Mr. Backupsy), or rename one of the two"; res=1
    else files_unit_copy; res=$?; fi
    if [[ -n "$FU_LEFT" ]]; then
        files_unbind
        FL_SAID[$FU_DIR]="$(jq -nc --arg run "$TS" --arg v "$FU_LEFT" '{run: $run, result: "left_out", code: null, value: $v}')"
        log "  $FU_KEY: nothing to copy - $FU_LEFT_T. What is on the disk stays as it is"
        return 2
    fi
    # whatever the step was that said no (cp, find, a record): with the disk pulled it is the disk, said once and not as the unit's fault
    if (( res != 0 )) && [[ -z "$FL_GIVE$FU_HELD" ]]; then files_gone; fi
    if (( res != 0 )) && [[ "$FL_GIVE" == "yanked" && -z "$FU_HELD" ]]; then FU_FAIL=""; files_failed; fi
    (( res == 0 )) || [[ "$FL_GIVE" != "full" ]] || files_need
    files_unbind
    FL_PHASE=""
    t1="$(date +%s)"
    if (( res == 0 )); then
        TGT_DONE_L[$FL_ID]+="$FU_KEY|1|$(( t1 - t0 ))|$t1"$'\n'
        files_noroom_note
        files_meant_over
        TGT_DISK[$FL_ID|last_ok]="$t1"                     # the disk proved fine until now (target_expected_write)
        FL_SAID[$FU_DIR]="$(jq -nc --arg run "$TS" '{run: $run, result: "ok", code: null, value: null}')"
        log "  state $FU_STATE: $FU_FILES files, $(human "$FU_BYTES")$( (( FU_VANISHED == 0 )) || echo ", $FU_VANISHED vanished while they were read")$( (( ${#FU_LIVE[@]} == 0 )) || echo " (read while in use)")"
        n="$(jq '[.[] | select(.n >= 3)] | length' <<<"$FU_BIG")"
        if (( n > 0 )); then log "  (large files that change every time, each state has them anew as a whole: $(jq -r '[.[] | select(.n >= 3) | .path] | .[0:5] | join(", ")' <<<"$FU_BIG")$( (( n <= 5 )) || echo " ..."))"; fi
        n="$(jq 'length' <<<"$FU_MISSED")"
        if (( n > 0 )); then
            warn_code target_files_missed "Target '$name': $n file(s) or folder(s) of $FU_KEY can't be read on the server, or are not in its snapshot - the copy has them as they last could be read, or not at all: $(jq -r '[.[0:5][].path] | join(", ")' <<<"$FU_MISSED")$( (( n <= 5 )) || echo " ...")" \
                id="$FL_ID" name="$name" unit="$FU_DIR" state="$FU_STATE" n="$n" path="$(jq -r '.[0].path' <<<"$FU_MISSED")"
        fi
        if (( ${#FU_HIDDEN[@]} > 0 )); then
            files_esc "${FU_HIDDEN[0]}"
            warn_code target_files_hidden "Target '$name': ${#FU_HIDDEN[@]} folder(s) of $FU_KEY not copied - each lies on one of its disks or pools under the name of a file on another one that comes first, and the file is in the copy (as the share shows it): $(jq -r '.hidden[0:5] | join(", ")' "$FL_TMP/state.json")$( (( ${#FU_HIDDEN[@]} <= 5 )) || echo " ...")" \
                id="$FL_ID" name="$name" unit="$FU_DIR" state="$FU_STATE" n="${#FU_HIDDEN[@]}" path="$FE"
        fi
        files_look "$FU_DIR" && files_prune "$FU_DIR" && files_look "$FU_DIR"
        return 0
    fi
    TGT_DONE_L[$FL_ID]+="$FU_KEY|0|$(( t1 - t0 ))|$t1"$'\n'
    if [[ -n "$FU_HELD" ]]; then
        FL_SAID[$FU_DIR]="$(jq -nc --arg run "$TS" --arg c "$FU_HELD" --arg v "$FU_HELD_V" '{run: $run, result: "held", code: $c, value: $v}')"
        if [[ -n "$FU_HELD_SAID" ]]; then log "  $FU_KEY: not copied - $FU_HELD_T (see above). What is on the disk stays as it is"
        else err_code target_files_held "Target '$name': $FU_KEY not copied - $FU_HELD_T. What is on the disk stays as it is" id="$FL_ID" name="$name" unit="$FU_DIR" why="$FU_HELD" value="$FU_HELD_V" last="$FU_N"; fi
    elif [[ "$FL_GIVE" == "full" || "$FU_FAIL" == "no_room" ]] && files_no_room; then :
    else
        [[ -n "$FU_FAIL" ]] || { FU_FAIL="unknown"; FU_FAIL_T="it ended without a reason"; }
        FL_SAID[$FU_DIR]="$(jq -nc --arg run "$TS" --arg c "$FU_FAIL" --arg v "$FU_FAIL_V" '{run: $run, result: "failed", code: $c, value: $v}')"
        case "$FL_GIVE" in
            yanked) log "  $FU_KEY: no new state - $FU_FAIL_T" ;;           # said once, for the disk
            *) err_code target_files_incomplete "Target '$name': no new state of $FU_KEY - $FU_FAIL_T. Its older states stay as they are" id="$FL_ID" name="$name" unit="$FU_DIR" why="$FU_FAIL" value="$FU_FAIL_V" last="$FU_N" ;;
        esac
    fi
    if [[ -z "$FL_GIVE" ]]; then files_look "$FU_DIR"; fi
    return 1
}
declare -gA FL_ODD=()
# files_order -> lines «kind<TAB>name<TAB>folder»: the backup place first - after minutes the disk carries what a new server needs -, the flash, the
# apps, the VMs and the shares, the smallest first (as large as on the disk, else as on the server; unknown: last). Last what parts.sh took
# out of the plan because a part of it is missing, and the shares that are nowhere any more and have files on the disk: held here too, with the
# reason in states.json
files_order() { { files_order_plan; files_order_held; } | awk '!seen[$0]++'; }
files_order_held() {
    local s t n f
    for s in "${!PART_SHARE[@]}"; do if [[ "$s" == "${DUMPS_SHARE:-}" || "$(share_mode "$s")" == "kopia" ]]; then printf 'share\t%s\t\n' "$s"; fi; done | LC_ALL=C sort
    while IFS= read -r s; do
        [[ -n "$s" && "$(share_mode "$s")" == "kopia" ]] && share_name_ok "$s" && files_nowhere "$s" || continue
        if jq -e --arg d "Shares/$s" 'any(.[]; .dir == $d and (.states[0].files // 0) > 0)' "$FL_TMP/units.json" >/dev/null; then printf 'share\t%s\t\n' "$s"; fi
    done < <(cfg_names share | LC_ALL=C sort)
    while IFS='|' read -r t n f; do if [[ -n "$f" && -n "${PART_ITEM[$t:$n]:-}" ]]; then printf '%s\t%s\t%s\n' "$t" "$n" "$f"; fi; done < <(files_items)
}
# files_order_none - 2.97: a share that was empty when it was set up (settings.ini has no id of it: the drift check's rule) and still is, with nothing of it
# on the disk: nobody waits for a copy of it
files_order_none() {
    local s
    while IFS= read -r s; do
        [[ -n "$s" && "$s" != "${DUMPS_SHARE:-}" && -z "${FL_SAID[Shares/$s]:-}" && "$(share_mode "$s")" == "kopia" && -z "$(cfg "share|$s|id")" ]] && files_nowhere "$s" || continue
        jq -e --arg d "Shares/$s" 'any(.[]; .dir == $d and (.states[0].files // 0) > 0)' "$FL_TMP/units.json" >/dev/null \
            || FL_SAID[Shares/$s]="$(jq -nc --arg run "$TS" --arg v "$s" '{run: $run, result: "left_out", code: null, value: $v}')"
    done < <(cfg_names share)
}
files_order_plan() {
    local it t n f s
    local -A on=()
    while IFS='|' read -r t n f; do [[ -z "$f" ]] || on["$t|$n"]="$f"; done < <(files_items)
    files_size() { # <dir> <the server's bytes>
        local b; b="$(jq -r --arg d "$1" '(.[] | select(.dir == $d) | .states[0].bytes) // empty' "$FL_TMP/units.json")"
        is_uint "$b" || b="$2"
        is_uint "$b" && printf '%s' "$b" || printf '999999999999999'
    }
    if [[ -n "${DUMPS_SHARE:-}" ]] && { in_list "$DUMPS_SHARE" "${PLAN_KOPIA[@]}" || [[ "$DUMPS_SHARE" == "${PLAN_TGT_PLACE:-}" ]]; }; then printf 'share\t%s\t\n' "$DUMPS_SHARE"; fi
    [[ "${PLAN_FLASH:-}" != "snapshot" ]] || printf 'flash\tflash\t\n'
    for it in "${PLAN_KITEMS[@]}"; do IFS='|' read -r t n f <<<"$it"; f="${on["$t|$n"]:-$f}"; [[ "$t" != "app" ]] || printf 'app\t%s\t%s\n' "$n" "$f"; done
    for it in "${PLAN_KITEMS[@]}"; do IFS='|' read -r t n f <<<"$it"; f="${on["$t|$n"]:-$f}"; [[ "$t" != "vm" ]] || printf '%s\tvm\t%s\t%s\n' "$(files_size "VMs/$f" "${VM_APPARENT[$n]:-}")" "$n" "$f"; done | LC_ALL=C sort -s -t $'\t' -k1,1n | cut -f2-
    for s in "${PLAN_KOPIA[@]}"; do [[ "$s" == "${DUMPS_SHARE:-}" ]] || printf '%s\tshare\t%s\t\n' "$(files_size "Shares/$s" "${INV_BYTES[$s]:-}")" "$s"; done | LC_ALL=C sort -s -t $'\t' -k1,1n | cut -f2-
    unset -f files_size
    return 0
}

# --- The step ---------------------------------------------------------------------------------------------------------------
# files_open <id> - the target taken, its disk open, everything on it read and judged. 1: nothing may be written there (said, TGT_OK)
files_open() {
    local id="$1" name="${TGT[$1|name]:-$1}" l
    FL_GIVE=""; FL_TIGHT=""; FL_PID=""; FL_CP_PID=""; FL_PHASE=""; FL_SESSION=""; FL_DOING=""; FL_UNSURE=""; FL_KEPT=""; FL_SIZE=0; FL_AVAIL=0; FL_SAID=(); FL_BEGUN=(); FL_ODD=(); FL_DISK=""; FL_DISK_WAS=""; FL_DISK_OLD=""; FL_DISK_WHY=""; FL_DISK_NEW=""; FL_TOKEN=""; FL_OPENS=0; FL_TAKEN=""; FL_TRUSTED='[]'
    FL_TMP="$(mktemp -d /tmp/uso-files.XXXXXX)" || { FL_TMP=""; TGT_OK[$id]="disk_error"; err "Target '$name': no folder in /tmp - nothing goes there"; return 1; }
    FL_ID="$id"
    if ! files_lock "$id"; then
        TGT_OK[$id]="busy"
        err_code target_files_held "Target '$name': something of an earlier run still writes to its disk and could not be ended - nothing goes there in this run. A restart of the server ends it" id="$id" name="$name" unit="" why=writer value=""
        return 1
    fi
    # what a run killed outright left in /tmp (both locks are ours: nobody works there)
    find /tmp -maxdepth 1 -type d -user root -name 'uso-files.??????' -mmin +1440 ! -path "$FL_TMP" -exec rm -rf -- {} + 2>/dev/null
    # where its disk is mounted, before it is: a disk mounted and then refused (another server's marker, another target's …) is
    # synced there by files_let_go - with no path that sync failed and the refusal was said as «the disk did not keep something»
    FL_MP="$(target_mount_point "$id")"; FL_ROOT="$FL_MP/${TGT[$id|folder]}"
    target_begin "$id" || return 1
    # review M2: this server took the disk over (the office's «Take over…», state/target-<id>/marker.json) after it last noted anything of it:
    # another server wrote on it in between - its token on the disk is no copy's and no sign of notes set back
    FL_TAKEN=""; l="$(jq -r 'select(type == "object" and .whose == "mine") | .adopted | numbers | floor' "$UB_STATE/target-$id/marker.json" 2>/dev/null)"
    if is_uint "$l"; then
        local st; st="$(stat -c %Y -- "$UB_STATE/target-$id/session.json" 2>/dev/null)"
        if ! is_uint "$st" || (( l >= st )); then FL_TAKEN=1; fi
    fi
    FL_SERVER="$(target_server_id)" || { TGT_OK[$id]="no_server_id"; err "Target '$name': this server's id can't be told - nothing goes there"; return 1; }
    if ! files_do "$UB_FILES_DO" _fl_facts "$FL_MP" "${TGT[$id|folder]}" "$FL_TMP/marker" "$FL_TMP/others" "$FL_TMP/ended"; then files_open_failed; return 1; fi
    if [[ -e "$FL_TMP/ended.unread" ]]; then
        rm -f -- "$FL_TMP/ended.unread"
        log "  (the note of the runs that ended cleanly ($UB_FILES_ENDED) could not be read - taken as none: what was in doubt for want of notes stays so)"
    fi
    FL_IDS="$(jq -c --arg me "$FL_SERVER" '[$me] + [.heir_of // empty | if type == "array" then .[] else . end | strings | select(test("^[0-9a-f]{16}$"))] | unique' "$FL_TMP/marker" 2>/dev/null)"
    [[ -n "$FL_IDS" ]] || FL_IDS="[\"$FL_SERVER\"]"
    files_confirm_read; files_seen_look
    files_session_read || { TGT_OK[$id]="disk_error"; err "Target '$name': no id for its disk - nothing is written there"; return 1; }
    files_free && files_look || { files_open_failed; return 1; }
    while IFS=$'\t' read -r _ _ l; do [[ -z "$l" ]] || FL_ODD[$l]=1; done <<<"$(grep -P '^X\t(Shares|Apps|VMs|Flash)\t' "$FL_TMP/scan.list")"
    files_session_open; l=$?
    if (( l == 2 )); then files_open_failed; return 1; fi
    (( l == 0 )) || { TGT_OK[$id]="disk_error"; err "Target '$name': its session could not be noted in $UB_STATE (no room there?) - nothing is written to the disk"; return 1; }
    FL_SESSION=1
    case "$FL_DISK_WAS" in
        clone)  if [[ -n "$FL_TAKEN" ]]; then
                    log "  (another server wrote on this disk since this server last did - it was taken over here; its newest state of each unit is compared with the server)"
                    return 0
                fi
                case "$FL_DISK_WHY" in
                    copy)     l="this disk is a copy of another disk of this target, made before that one was last used here" ;;
                    set_back) l="this disk was used here after this server's notes about it end - the notes were set back (the office's data restored or rolled back, say)" ;;
                    *)        l="this disk and this server's notes about it don't match - it is a copy of another disk of this target, or the notes were set back (the office's data restored or rolled back, say)" ;;
                esac
                if [[ -n "$FL_DISK_NEW" ]]; then log "  ($l. It could not be given an id of its own yet: the newest state of each unit on it is compared with the server)"
                else warn_code target_files_twin "Target '$name': $l. From now on it has an id of its own, and in this run the newest state of each unit on it is compared with the server" \
                    id="$id" name="$name" disk="$FL_DISK" was="$FL_DISK_OLD" why="$FL_DISK_WHY"; fi ;;
        legacy) [[ "$FL_NORECORD" != true ]] || log "  (this disk had no id of its own yet, another disk of this target has one: the newest state of each unit on it is compared with the server)" ;;
    esac
    return 0
}
# files_not_copied <line of files_order ...> -> «Shares/Fotos, VMs/win»: the units of this run without a new state (nor left out by the user)
files_not_copied() {
    local l kind n f d out=""
    for l in "$@"; do
        IFS=$'\t' read -r kind n f <<<"$l"
        d="$(files_unit_dir "$kind" "$n" "$f")"
        case "$(jq -r '.result // ""' <<<"${FL_SAID[$d]:-null}" 2>/dev/null)" in ok|left_out) ;; *) out+="${out:+, }$d" ;; esac
    done
    printf '%s' "$out"
}
files_open_failed() {
    [[ -n "$FL_GIVE" ]] || files_gone || FL_GIVE="changed"
    TGT_OK[$FL_ID]="disk_error"; [[ "$FL_GIVE" != "yanked" ]] || { TGT_OK[$FL_ID]="yanked"; return 0; }
    err "Target '${TGT[$FL_ID|name]:-$FL_ID}': what is on its disk can't be read (see $LOG_FILE) - nothing is written there"
}
target_files_phase() {
    local id="$1" name="${TGT[$1|name]:-$1}" kind n f nd=0 nf=0 l full=""
    local -a order=()
    array_stop_check "before $name"
    TGT_STARTED[$id]="$(date +%s)"
    if ! files_open "$id"; then
        TGT_RESULT[$id]="skipped"; [[ "${TGT_OK[$id]}" =~ ^(disk_error|yanked)$ ]] && TGT_RESULT[$id]="failed"
        log "Target $name: left out (${TGT_OK[$id]})"
    else
        TGT_RESULT[$id]="running"; status_write
        log "Target $name: plain files on its disk, $(human "$FL_AVAIL") free$( [[ -z "${TGT_FIRST[$id]:-}" ]] || echo " - its first copy")"
        # said only for what this run really compares (round 5, review W2): a newest state, or an unfinished copy, of a run in doubt -
        # a run in doubt stays so as long as a state of it is on the disk, the comparing is done once
        l="$(jq -r --argjson u "$FL_UNCLEAN" --argjson t "$FL_TRUSTED" '[.[] | (.states[0].run // empty), (.neu.run? // empty | strings)] | unique
            | map(. as $r | select(any($u[]; . == $r))) | if . == [] then "" elif (. - $t) != [] then "doubt" else "noted" end' "$FL_TMP/units.json" 2>/dev/null)"
        if [[ "$l" == "doubt" ]]; then log "  (its last time did not end cleanly - what that run wrote is compared with the server)"
        elif [[ "$l" == "noted" ]]; then log "  (this server's notes don't know the disk's newest states - each is compared with the server; the run that made them ended cleanly, as noted on the disk)"; fi
        l="$(jq -r '[.[] | .dir as $d | .unclear[] | "\($d)/\(.)"] | join(", ")' "$FL_TMP/units.json")"
        [[ -z "$l" ]] || log "  (dated folders without a valid record - never used, never deleted: ${l:0:1000})"
        files_seen_say
        # what earlier runs left, then the retention, and only then the room: fewer states must free room on a full disk too
        files_prune; [[ -n "$FL_GIVE" ]] || files_look || files_open_failed
        mapfile -t order < <(files_order); FL_UNITS="$(files_order_plan | LC_ALL=C sort -u | grep -c .)"
        if [[ -z "$FL_GIVE" ]] && files_still files_tight; then
            files_unfinished_drop && files_look
            [[ -n "$FL_GIVE" ]] || ! files_still files_full || full=1
        fi
        if [[ -n "$full" ]]; then FL_GIVE="full"
        elif [[ -z "$FL_GIVE" ]]; then
            if [[ "$(jq '[.[].states[]] | length' "$FL_TMP/units.json")" == 0 ]] && ! files_write _fl_reflink "$FL_MP"; then
                TGT_OK[$id]="disk_error"; FL_GIVE="${FL_GIVE:-changed}"
                err "Target '$name': its filesystem can't share blocks between files (reflinks) - nothing goes there. Let Mr. Backupsy format the disk"
            fi
            [[ -n "$FL_GIVE" ]] || { files_readme >"$FL_TMP/readme"; files_write _fl_readme "$FL_TMP/readme" "$FL_MP/$UB_FILES_README" || log "  (the text '$UB_FILES_README' could not be written)"; }
            [[ -n "$FL_GIVE" ]] || files_write _fl_reserve "$FL_MP/$UB_FILES_RESERVE" || log "  (no reserve for deleting on the disk: $(head -n 1 "$FL_TMP/do"))"
            for l in "${order[@]}"; do
                [[ -z "$FL_GIVE" ]] || break
                # full by what this run copied: the rest is not tried one by one
                if files_full && files_still files_full; then FL_GIVE="full"; break; fi
                [[ -z "$FL_GIVE" ]] || break
                IFS=$'\t' read -r kind n f <<<"$l"
                files_unit "$kind" "$n" "$f"
                case $? in 0) nd=$((nd+1)) ;; 2) ;; *) nf=$((nf+1)) ;; esac
            done
            files_order_none
        fi
        if (( nf == 0 )) && [[ -z "$FL_GIVE" ]]; then TGT_RESULT[$id]="ok"
        elif (( nd > 0 )); then TGT_RESULT[$id]="warnings"
        else TGT_RESULT[$id]="failed"; fi
        case "$FL_GIVE" in
            "")     ;;
            full)   TGT_OK[$id]="full"; TGT_RESULT[$id]="failed"; files_free; files_full_say "$(files_not_copied "${order[@]}")" ;;
            yanked) TGT_OK[$id]="yanked"; TGT_RESULT[$id]="failed" ;;         # said by target_storage_close
            sync)   TGT_OK[$id]="disk_error"; TGT_RESULT[$id]="failed"
                    err_code target_files_sync "Target '$name': the disk did not keep something that was written to it - the rest was not tried. What this run copied is compared again in the next one. Check the disk and its cable" id="$id" name="$name" ;;
            *)      (( nf > 0 )) || [[ "${TGT_OK[$id]}" == "disk_error" ]] || err "Target '$name': its disk gave up ($FL_GIVE) - nothing more goes there in this run"
                    TGT_OK[$id]="disk_error"; TGT_RESULT[$id]="failed" ;;
        esac
        files_suspects_say
        if [[ -n "$FL_KEPT" && -z "$FL_GIVE" ]]; then
            warn_code target_files_undeleted "Target '$name': something old of $FL_KEPT on its disk can't be deleted - the room it takes does not come back. The states are not touched by it. If it goes on, check the disk" \
                id="$id" name="$name" unit="$FL_KEPT"
            [[ "${TGT_RESULT[$id]}" == "ok" ]] && TGT_RESULT[$id]="warnings"
        fi
        if [[ -z "$FL_GIVE" ]] && target_place_missing "$id"; then
            warn "The backup place '$DUMPS_SHARE' did not go to $name tonight - a new server could not be set up from it"
            [[ "${TGT_RESULT[$id]}" == "ok" ]] && TGT_RESULT[$id]="warnings"
        fi
        if [[ -z "$FL_GIVE" ]]; then files_free; files_tight_say || files_low_say; else files_free; fi
        (( nf == 0 )) && [[ -z "$FL_GIVE" ]] && files_whole && TGT_DISK[$id|whole]=1
        files_states_write
        l="${TGT_DISK[$id|oldest]:-}"
        log "Target $name: $nd copied, $nf not, $(human "$FL_AVAIL") free$( [[ -z "$l" ]] || { [[ "${l%% *}" == 0 ]] && echo " - ${l#* } has no copy on it yet" || echo " - copied longest ago: ${l#* }, its newest state of $(date -d "@${l%% *}" '+%Y-%m-%d %H:%M')"; } )"
        [[ -n "${TGT_DISK[$id|whole]:-}" ]] || (( nd == 0 )) || log "  (not every unit got its copy tonight: the disk's «last copy» stays at its last whole one)"
    fi
    ST_TGT_ID=""; ST_TGT_CUR=""
    files_let_go
    files_clean_up
    status_write
}

# --- A unit's states deleted: the user's word (backup.sh --target-forget) ------------------------------------------------------
# target_forget <id> <unit dir, or "" with a folder: all of it> [<another server's folder> [<states>]] -> FG_WHY, FG_N (states deleted), FG_LEFT, FG_BEFORE,
# FG_AFTER. For a unit nobody backs up any more, and for the folder a server left on a disk that was taken over. The same locks and
# checks as a run, the same deleter as the retention. Asked for while the unit is still backed up: refused - but for the states of an app or a VM
# of another name in its folder (files_names). <states>: how many the user was shown and said yes to; not that many on the disk: nothing is
# deleted (why `states`), and states.json says how many there are
FG_WHY=""; FG_N=0; FG_LEFT=0; FG_BEFORE=0; FG_AFTER=0
_fl_tidy() { # <server's folder> <unit> [<1: the folder too>] - nothing left in it: the empty folders go (rmdir only; a folder forgotten
             # altogether takes its note of clean ends along, files_ended_note: it speaks only of the states deleted)
    [[ -d "$1/$2/.uso" && ! -L "$1/$2/.uso" ]] && { rm -f -- "$1/$2/.uso/neu.json" "$1/$2/.uso/neu.json.tmp"; rmdir -- "$1/$2/.uso" 2>/dev/null; }
    rmdir -- "$1/$2" 2>/dev/null; [[ "$2" != */* ]] || rmdir -- "$1/${2%%/*}" 2>/dev/null
    if [[ -n "${3:-}" ]]; then
        [[ -L "$1/$UB_FILES_ENDED" ]] || rm -f -- "$1/$UB_FILES_ENDED"
        rmdir -- "$1" 2>/dev/null
    fi
    sync -- "${1%/*}"
}
target_forget() {
    local id="$1" unit="$2" folder="${3:-}" want="${4:-}" dir st now="" whole=""
    local ids; local -a dirs=()
    FG_WHY=""; FG_N=0; FG_LEFT=0; FL_FORGET=1
    [[ -z "$folder" || "$folder" =~ $UB_TGT_FOLDER_RE ]] || { FG_WHY="folder"; return 1; }
    [[ "$folder" != "${TGT[$id|folder]:-}" ]] || folder=""
    [[ -n "$unit" || -n "$folder" ]] || { FG_WHY="unit"; return 1; }
    [[ -z "$unit" || ( "$unit" =~ ^((Shares|Apps|VMs)/[^/]+|Flash)$ && "$unit" != */. && "$unit" != */.. && "$unit" != *[[:cntrl:]]* ) ]] || { FG_WHY="unit"; return 1; }
    if [[ -z "$folder" ]] && ! [[ "$unit" =~ ^(Apps|VMs)/ ]]; then
        while IFS= read -r dir; do [[ "$dir" != "$unit" ]] || { FG_WHY="still_backed_up"; return 1; }; done <<<"$(files_configured)"
    fi
    TGT_OK[$id]="yes"; TGT_RESULT[$id]=""
    files_open "$id" || { FG_WHY="${TGT_OK[$id]}"; [[ "$FG_WHY" != "yes" ]] || FG_WHY="disk_error"; return 1; }
    if [[ -n "$folder" ]]; then
        grep -Fxq -- "$folder" "$FL_TMP/others" || { FG_WHY="unknown"; return 1; }
        ids="$FL_IDS"; FL_ROOT="$FL_MP/$folder"; FL_IDS='["*"]'; FL_CONFIRM='{}'
        files_look || { FG_WHY="disk_error"; return 1; }
    fi
    # which folder is an app's or a VM's is known only with the disk open (files_items)
    if [[ -z "$folder" ]]; then while IFS= read -r dir; do [[ "$dir" != "$unit" ]] || now=1; done <<<"$(files_configured)"; fi
    if [[ -n "$now" ]] && ! jq -e --arg u "$unit" --arg names "$(files_names)" "$UB_FILES_FORMER"'any(.[]; .dir == $u and former($names) != null)' "$FL_TMP/units.json" >/dev/null; then FG_WHY="still_backed_up"; return 1; fi
    FG_BEFORE="$FL_AVAIL"
    [[ -n "$unit" ]] || whole="$folder"
    mapfile -t dirs < <(jq -r --arg u "$unit" '.[] | select($u == "" or .dir == $u) | .dir' "$FL_TMP/units.json")
    (( ${#dirs[@]} )) || { FG_WHY="unknown"; return 1; }
    if [[ -n "$want" && "$(jq -r --arg u "$unit" '[.[] | select($u == "" or .dir == $u) | .states | length] | add // 0' "$FL_TMP/units.json")" != "$want" ]]; then
        [[ -n "$folder" ]] || files_states_write
        FG_WHY="states"; return 1
    fi
    for dir in "${dirs[@]}"; do
        while IFS= read -r st; do
            [[ -n "$st" && -z "$FL_GIVE" ]] || continue
            files_drop "$dir" "$st" && { FG_N=$((FG_N+1)); log "  $dir: the state $st deleted"; }
        done <<<"$(jq -r --arg d "$dir" '.[] | select(.dir == $d) | .states | reverse[].state' "$FL_TMP/units.json")"
        [[ -n "$FL_GIVE" || "$(jq -r --arg d "$dir" '.[] | select(.dir == $d) | .neu != null' "$FL_TMP/units.json")" != "true" ]] || files_neu_drop "$dir"
        while IFS= read -r st; do [[ -z "$st" || -n "$FL_GIVE" ]] || files_rm "$dir" "$st"; done <<<"$(jq -r --arg d "$dir" '.[] | select(.dir == $d) | .weg[]' "$FL_TMP/units.json")"
        # the folder itself (and its note of clean ends) only when the whole folder is forgotten, never for one unit of it (round 6, review 5 K2)
        [[ -n "$FL_GIVE" ]] || { files_there && files_write _fl_tidy "$FL_ROOT" "$dir" "$whole"; }
    done
    [[ -n "$FL_GIVE" ]] || files_sync
    if [[ -z "$FL_GIVE" ]] && files_look && files_free; then
        FG_LEFT="$(jq --arg u "$unit" '[.[] | select($u == "" or .dir == $u) | (.states | length) + (.unclear | length)] | add // 0' "$FL_TMP/units.json")"; FG_AFTER="$FL_AVAIL"
    fi
    if [[ -n "$folder" && -z "$FL_GIVE" ]]; then         # the list for the pages is this server's own folder again
        FL_ROOT="$FL_MP/${TGT[$id|folder]}"; FL_IDS="$ids"; files_confirm_read
        files_do "$UB_FILES_DO" _fl_facts "$FL_MP" "${TGT[$id|folder]}" "$FL_TMP/marker" "$FL_TMP/others"; files_look
    fi
    [[ -n "$FL_GIVE" ]] || files_states_write
    case "$FL_GIVE" in "") ;; yanked) FG_WHY="yanked" ;; *) FG_WHY="disk_error" ;; esac
    [[ -z "$FG_WHY" ]] && (( FG_LEFT > 0 )) && FG_WHY="left"
    [[ -z "$FG_WHY" ]]
}

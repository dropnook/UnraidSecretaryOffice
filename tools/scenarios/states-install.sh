#!/bin/bash
# tools/scenarios/states-install.sh — the office's version, install and hand-edited files, the J states (OS-*, IN-*) of
# zustaende.md (H4, resilience wave 1b). Sourced by lib.sh; uses states-common.sh. Tower and USOTest3VM (never USOPartner).
#
#   office_keep <id> / office_back <id>   everything an install or a remove touches kept first — the data folder, the
#                         plugin's RAM folder (dev-synced code too), its flash folder (but the harness's own files), the
#                         installed .plg, root's authorized_keys (a remove takes the partner lines away), Ms. Dustdevil's
#                         storerooms and Mr. Restori's set-aside places on the flash and in libvirt.img (a remove since
#                         1.99.7 deletes them) — and put back exactly: the kept .plg installed again (`forced`), the
#                         folders over it (the flash folder made again: a remove since 1.99.7 deletes it), the data
#                         folder as kept (the state's own is removed — never set aside as <data>.aside-*: base.sh's CARRY
#                         takes the newest of those), cron rebuilt, the agent started
#   office_remove <cmd…>  every `plugin remove` of the office by the harness runs through it (the command: _st_plugin's or a
#                         flow's _of_run): the harness's own files of the flash folder (scenarios.env, scenarios-*) kept
#                         aside and put back, the office's share kept (below); the command's exit, 3 nothing removed
#                         (they couldn't be kept aside), 4 they couldn't be put back (they wait in $ST_HARNESS_ASIDE)
#   plugin_install <id> <url|latest|previous|vX.Y.Z|worktree>   Unraid's `plugin install … forced` (a lower version too);
#                         previous = the release before the newest on GitHub; worktree = this tree built by plugin/build.sh
#                         (plugin version <today>z) with its package laid on the flash first, so nothing is downloaded
#   plugin_remove <id>    Unraid's `plugin remove` (the office's own remove script runs; through office_remove)
#   data_fixture <id> <name>   the data folder of an old install (scenarios-cache/fixtures/data-<name>.tar beside the
#                         data folder) in place of the current one, the agent stopped
#   data_fixture_make <name> <tag>   (Tower: 1.60's engine can't plan with Docker off) that release installed, a fresh data folder, desks hired, Mr. Backupsy's
#                         plan applied as proposed (its P), schedules — tarred into scenarios-cache/fixtures/, office put back
#   ini_edit <id> <variant> / ini_restore <id>    settings.ini by hand: unknown crlf bom dup gone-section zero-ret
#                         preset-bad mode-off-by-hand perms owner
#   mv_ini_edit <id> / mv_ini_restore <id>        smart_mover.ini by hand: a value out of range, a foreign key, `mover_bin =`
#
# States: OS-73 OS-74 IN-FRESH IN-UPDATE-PREV IN-UPDATE-OLD IN-DOWNGRADE IN-TAKEOVER IN-HANDEDIT-<VARIANT>
# IN-INI-MISSING IN-MOVERELLI-INI-HANDEDIT. Notes: $KEEP/state-<id>.env.

ST_PLG_NAME=unraid-secretary-office
ST_PLG_FLASH=/boot/config/plugins/$ST_PLG_NAME
ST_PLG_REPO=dropnook/UnraidSecretaryOffice
ST_KEYS=(/root/.ssh/authorized_keys /boot/config/ssh/root/authorized_keys)
# the harness's own files in the office's flash folder — never the office's: scenarios.env (the secrets, 0600) and
# scenarios-* (the USO network's and the partner test bed's keys, base.sh's asides and profile, the pairing carried, the
# mixed profile's objects)
ST_HARNESS_FILES='^scenarios(\.env|-.+)$'
# where office_remove keeps them while a remove runs: RAM, root only — never under $KEEP (the reports and INV-NO-SECRET
# read it), never in the flash folder the remove deletes
ST_HARNESS_ASIDE=/root/.uso-scenarios-flash
# Ms. Dustdevil's storerooms and Mr. Restori's set-aside places on the flash and in libvirt.img (agent/lib/util.php
# OFFICE_STOREROOM…, OFFICE_ASIDE…): a remove since 1.99.7 deletes them (agent/lib/leftovers.php officeRemoveHidden())
ST_OFFICE_HIDDEN=(/boot/config/{.,_}UnraidSecretaryOffice-{trash,restore} /etc/libvirt/{.,_}UnraidSecretaryOffice-{trash,restore})

declare -F _st_fp_add >/dev/null || _st_fp_add() { [[ " ${ST_FP_EXTRA[*]-} " == *" $1 "* ]] || ST_FP_EXTRA+=("$1"); }
declare -F _st_keep_env >/dev/null || _st_keep_env() {
    local f=${KEEP:-/tmp/uso-keep/states}/state-${1,,}.env kv; shift
    mkdir -p "$(dirname "$f")"
    for kv in "$@"; do printf '%s\n' "$kv" >> "$f"; done
}
_st_fp_install() {
    echo "## office install"
    echo "plg $(_st_plg_version) office $(_st_office_version)"
    ls /var/log/plugins/"$ST_PLG_NAME".plg 2>/dev/null
    (cd "$ST_PLG_FLASH" 2>/dev/null && ls | grep -vE "$ST_HARNESS_FILES" | while read -r f; do [[ -f $f ]] && md5sum "$f" || echo "$f/"; done)
    (cd "$P" 2>/dev/null && find . -type f -not -path './data/*' -print0 | sort -z | xargs -0 md5sum | md5sum | sed 's/^/code /')
    for f in "${ST_KEYS[@]}"; do [[ -f $f ]] && echo "keys $f $(grep -c 'uso-' "$f") $(md5sum < "$f" | cut -c1-12)"; done
    md5sum "$UB/settings.ini" "$D/moverelli/smart_mover.ini" 2>/dev/null | sed "s|$D/||"
    stat -c 'settings.ini %a %U' "$UB/settings.ini" 2>/dev/null
    jq -c '.hired | keys' "$D/office/staff.json" 2>/dev/null
}
_st_fp_add _st_fp_install

_st_office_version() { sed -n "s/^const OFFICE_VERSION = '\([^']*\)'.*/\1/p" "$P/src/bootstrap.php" 2>/dev/null; }
_st_plg_version() { sed -n 's/^<!ENTITY version *"\([^"]*\)">.*/\1/p' "/boot/config/plugins/$ST_PLG_NAME.plg" 2>/dev/null; }
_st_plugin() { _st_clean timeout 900 /usr/local/sbin/plugin "$@" > "$KEEP/plugin.out" 2>&1; }
_st_agent_up() { [[ -f $RUN/agent.json ]] && (( $(date +%s) - $(stat -c %Y "$RUN/agent.json") < 30 )) && grep -q '"running":true' "$RUN/agent.json"; }
_st_agent_stop() { [[ -f $P/scripts/agent.sh ]] && _st_clean bash "$P/scripts/agent.sh" stop >/dev/null 2>&1; return 0; }
_st_agent_start() { _st_clean bash "$P/scripts/agent.sh" start >/dev/null 2>&1; _st_until 90 _st_agent_up; }

office_keep() {
    local id=$1 dir f; dir=$(_st_dir "$id")/office
    [[ -f $dir/kept ]] && return 0
    mkdir -p "$dir" || return 1
    tar -C "$(dirname "$D")" -cf "$dir/data.tar" "$(basename "$D")" || return 1
    tar -C "$P" -cf "$dir/plugin.tar" . || return 1
    tar -C "$ST_PLG_FLASH" --exclude ./scenarios.env --exclude './scenarios-*' -cf "$dir/flash.tar" . || return 1
    cp -p "/boot/config/plugins/$ST_PLG_NAME.plg" "$dir/plg" || return 1
    local hidden=()
    for f in "${ST_OFFICE_HIDDEN[@]}"; do [[ -d $f && ! -L $f ]] && hidden+=("${f#/}"); done
    if ((${#hidden[@]})); then tar -C / -cf "$dir/hidden.tar" -- "${hidden[@]}" || return 1; fi
    for f in "${ST_KEYS[@]}"; do [[ -f $f ]] && cp -p "$f" "$dir/keys.$(md5sum <<<"$f" | cut -c1-8)"; done
    printf '%s %s\n' "$(_st_plg_version)" "$(_st_office_version)" > "$dir/kept"
    say "office_keep: the office as it is kept (plugin $(_st_plg_version), office $(_st_office_version))"
}
office_back() {
    local id=$1 dir f k rc; dir=$(_st_dir "$id")/office
    [[ -f $dir/kept ]] || return 0
    _st_agent_stop
    if [[ -f /var/log/plugins/$ST_PLG_NAME.plg ]]; then
        office_remove _st_plugin remove "$ST_PLG_NAME.plg"
        rc=$?
        ((rc == 3 || rc == 4)) && { say "office_back: the harness's own files kept aside or put back wrong (office_remove $rc) — stopped"; return 1; }
    fi
    # the flash folder as it was: a remove since 1.99.7 deletes it (made again), an older one left the office's files
    # there — what the state's installs left goes; the harness's own files stay (office_remove put them back)
    mkdir -p "$ST_PLG_FLASH" || return 1
    find "$ST_PLG_FLASH" -mindepth 1 -maxdepth 1 ! -name scenarios.env ! -name 'scenarios-*' -exec rm -rf -- {} + 2>/dev/null
    tar -C "$ST_PLG_FLASH" -xpf "$dir/flash.tar" || return 1
    # the storerooms and set-aside places the remove deleted (what is there now stays as it is)
    if [[ -f $dir/hidden.tar ]]; then tar -C / --skip-old-files -xpf "$dir/hidden.tar" || return 1; fi
    cp -p "$dir/plg" "/boot/config/plugins/$ST_PLG_NAME.plg" || return 1
    _st_plugin install "/boot/config/plugins/$ST_PLG_NAME.plg" forced
    [[ -f /var/log/plugins/$ST_PLG_NAME.plg ]] || { say "office_back: the kept .plg didn't install: $(tail -3 "$KEEP/plugin.out" | tr '\n' ' ')"; return 1; }
    _st_agent_stop
    # the code as it ran (a dev-synced tree is not the package), the data folder as it was
    find "$P" -mindepth 1 -maxdepth 1 -exec rm -rf -- {} + && tar -C "$P" -xpf "$dir/plugin.tar" || return 1
    # the state's data folder goes (a <data>.aside-* would be taken for base.sh's: its CARRY picks the newest one) —
    # once nothing of the office writes there: an install's agent hands a look (setup.sh) to atd, which outlives the
    # agent's stop and writes state/ while rm runs («Directory not empty», batch E O1, 2026-10-20)
    _st_jobs_quiet 300 || say "office_back: a job of the office still runs: $(pgrep -af "$ST_JOBS" | head -1 | cut -c1-120)"
    local i
    for ((i = 0; i < 3; i++)); do
        [[ -e $D ]] || break
        rm -rf -- "$D" 2>"$KEEP/office-back-rm.err" && break
        say "office_back: $(head -1 "$KEEP/office-back-rm.err") — again"
        _st_agent_stop; _st_jobs_quiet 120; sleep 2
    done
    [[ -e $D ]] && { say "office_back: the state's data folder could not be removed"; return 1; }
    tar -C "$(dirname "$D")" -xpf "$dir/data.tar" || return 1
    tar -C "$ST_PLG_FLASH" -xpf "$dir/flash.tar"            # the install's script may have rewritten cfg or cron
    for f in "${ST_KEYS[@]}"; do k=$dir/keys.$(md5sum <<<"$f" | cut -c1-8); [[ -f $k ]] && cp -p "$k" "$f"; done
    /usr/local/sbin/update_cron >/dev/null 2>&1
    _st_agent_start || { say "office_back: no heartbeat after the restore"; return 1; }
    say "office_back: the office back (plugin $(_st_plg_version), office $(_st_office_version))"
    rm -rf -- "$dir"
}

# ------------------------------------------------------------------------------------ a plugin remove by the harness
# The remove since 1.99.7 leaves nothing of the office (the .plg's remove): its flash folder goes whole — with it the
# harness's own files there (scenarios.env, scenarios-*: release 1.99.7's step 6b lost them on USOTest3VM) — and an
# empty share UnraidSecretaryOffice goes by Unraid's Delete (with its ZFS dataset; Tower's base has an empty one).
# _st_harness_aside: the harness's files into $ST_HARNESS_ASIDE/flash.tar (0600, folder 0700) — a put-aside a killed
# run left put back first. _st_harness_back: what of it is missing in the flash folder put back (the folder made when
# gone; a file there now stays as it is), then the put-aside deleted — kept, and said, when anything couldn't go back.
_st_harness_names() { (cd "$ST_PLG_FLASH" 2>/dev/null && ls -A | grep -E "$ST_HARNESS_FILES"); }
_st_harness_back() {
    local t=$ST_HARNESS_ASIDE/flash.tar n miss=()
    [[ -f $t ]] || return 0
    mkdir -p "$ST_PLG_FLASH" && tar -C "$ST_PLG_FLASH" --skip-old-files --no-same-owner -xf "$t" 2>/dev/null
    while IFS= read -r n; do [[ -e $ST_PLG_FLASH/${n%/} ]] || miss+=("${n%/}"); done < <(tar -tf "$t")
    if ((${#miss[@]})); then say "the harness's own flash files NOT all put back — they wait in $t: ${miss[*]:0:5}"; return 1; fi
    rm -rf -- "$ST_HARNESS_ASIDE"
}
_st_harness_aside() {
    local names
    _st_harness_back || return 1
    mapfile -t names < <(_st_harness_names)
    ((${#names[@]})) || return 0
    (umask 077 && mkdir -p "$ST_HARNESS_ASIDE" && chmod 700 "$ST_HARNESS_ASIDE" \
        && tar -C "$ST_PLG_FLASH" -cf "$ST_HARNESS_ASIDE/flash.tar.new" -- "${names[@]}" \
        && mv -f "$ST_HARNESS_ASIDE/flash.tar.new" "$ST_HARNESS_ASIDE/flash.tar") \
        || { rm -f "$ST_HARNESS_ASIDE/flash.tar.new"; return 1; }
}
# _st_share_hold → the path of a file of the harness's put into the office's share for the remove's moment (on the pool
# shares.ini names for it, else the first awake base that has its folder), so the remove sees it not empty and keeps it;
# nothing printed when there is no folder to put it in (the share isn't there, or only on a disk asleep or a real one)
_st_share_hold() {
    local s=UnraidSecretaryOffice b f cands=()
    b=$(awk -v s="[\"$s\"]" '$0==s{f=1; next} /^\[/{f=0} f && /^cachePool=/' "$ST_SHARES_INI" 2>/dev/null | sed -n 's/^cachePool="\(.*\)"$/\1/p')
    [[ -n $b ]] && cands+=("$b")
    declare -F bases >/dev/null && cands+=($(bases))
    for b in "${cands[@]}"; do
        declare -F base_asleep >/dev/null && base_asleep "$b" && continue
        [[ -d /mnt/$b/$s && ! -L /mnt/$b/$s ]] || continue
        f=/mnt/$b/$s/.uso-scenarios-keep-share
        : >"$f" 2>/dev/null && { printf '%s' "$f"; return 0; }
    done
    return 0
}
# office_remove <cmd…> — the one way the harness runs a `plugin remove` of the office (see the header)
office_remove() {
    local rc hold
    _st_harness_aside || { say "office_remove: the harness's own flash files could not be kept aside — nothing removed"; return 3; }
    hold=$(_st_share_hold)
    [[ -n $hold ]] && say "office_remove: the office's share kept through the remove by a file of the harness's (${hold%/*}: an empty one goes)"
    "$@"
    rc=$?
    [[ -n $hold ]] && rm -f -- "$hold"
    _st_harness_back || return 4
    return "$rc"
}

# the office's jobs (base.sh's pattern) and atd's queue of them: none
ST_JOBS="^((/usr)?(/bin/)?bash $P/backup/(backup|setup)\.sh|([^ ]*/)?php $P/agent/agent\.php job )"
_st_office_atq() { local id; for id in $(atq 2>/dev/null | awk '{print $1}'); do at -c "$id" 2>/dev/null | grep -q "$ST_PLG_NAME" && echo "$id"; done; }
_st_jobs_none() { ! pgrep -f "$ST_JOBS" >/dev/null && [[ -z $(_st_office_atq) ]]; }
_st_jobs_quiet() { _st_until "$1" _st_jobs_none; }

# _st_build_tree → the path of a .plg built from this tree (plugin/build.sh, plugin version <today>z — newer than any
# release of today by strcmp), its package laid on the flash first so the install downloads nothing
_st_build_tree() {
    local office ver
    office=$(sed -n "s/^const OFFICE_VERSION = '\([^']*\)'.*/\1/p" "$SC_TREE/src/bootstrap.php")
    ver=$(date -u +%Y.%m.%d)z
    (cd "$SC_TREE" && bash plugin/build.sh "$office" "$ver") > "$KEEP/build.out" 2>&1 \
        || { say "plugin/build.sh failed: $(tail -2 "$KEEP/build.out" | tr '\n' ' ')"; return 1; }
    cp -p "$SC_TREE/dist/$ST_PLG_NAME-$ver.txz" "$ST_PLG_FLASH/" || return 1
    printf '%s' "$SC_TREE/dist/$ST_PLG_NAME.plg"
}

_st_plg_url() { printf 'https://github.com/%s/releases/download/%s/%s.plg' "$ST_PLG_REPO" "$1" "$ST_PLG_NAME"; }
# GitHub's releases, newest first. Its API allows 60 calls an hour unasked: a release's step 6b ran it dry (1.70.3,
# 2026-10-22: «GitHub's release list didn't answer» — IN-DOWNGRADE/IN-UPDATE-PREV red), so the last answer is kept
# (scenarios-cache/release-tags.txt): fresh for 10 min, and a day old still taken when GitHub doesn't answer twice
_st_release_tags() {
    local c f t i
    c=$(_st_cache release-tags.txt)
    if [[ -s $c ]] && (( $(date +%s) - $(stat -c %Y "$c") < 600 )); then cat "$c"; return 0; fi
    for i in 1 2; do
        t=$(curl -fsSL --max-time 20 "https://api.github.com/repos/$ST_PLG_REPO/releases?per_page=10" 2>/dev/null \
            | jq -r '.[] | select(.draft == false and .prerelease == false) | .tag_name' 2>/dev/null)
        if [[ -n $t ]]; then mkdir -p "$(dirname "$c")" && printf '%s\n' "$t" > "$c.new" && mv -f "$c.new" "$c"; printf '%s\n' "$t"; return 0; fi
        sleep 5
    done
    if [[ -s $c ]] && (( $(date +%s) - $(stat -c %Y "$c") < 86400 )); then say "GitHub's release list didn't answer — its answer of $(date -r "$c" +%H:%M) taken"; cat "$c"; return 0; fi
    return 1
}

plugin_install() {
    local id=$1 what=$2 plg tag
    office_keep "$id" || return 1
    case $what in
        http*://*) plg=$what ;;
        latest) tag=$(_st_release_tags | sed -n 1p); plg=$(_st_plg_url "$tag") ;;
        previous) tag=$(_st_release_tags | sed -n 2p); plg=$(_st_plg_url "$tag") ;;
        v[0-9]*) tag=$what; plg=$(_st_plg_url "$tag") ;;
        worktree) plg=$(_st_build_tree) || return 1 ;;
        *) say "plugin_install: url|latest|previous|vX.Y.Z|worktree, not $what"; return 1 ;;
    esac
    [[ $what == previous || $what == latest ]] && [[ -z $tag ]] && { say "plugin_install: GitHub's release list didn't answer"; return 1; }
    _st_plugin install "$plg" forced
    [[ -f /var/log/plugins/$ST_PLG_NAME.plg ]] || { say "plugin_install: $plg didn't install: $(tail -3 "$KEEP/plugin.out" | tr '\n' ' ')"; return 1; }
    _st_until 90 _st_agent_up || say "note: no fresh heartbeat 90 s after the install"
    _st_keep_env "$id" PLG="$(_st_plg_version)" OFFICE="$(_st_office_version)" FROM="$(cut -d' ' -f2 "$(_st_dir "$id")/office/kept")" SOURCE="${tag:-$what}"
    say "plugin_install: $what → plugin $(_st_plg_version), office $(_st_office_version)"
}
plugin_remove() {
    local id=$1 rc
    office_keep "$id" || return 1
    office_remove _st_plugin remove "$ST_PLG_NAME.plg"
    rc=$?
    ((rc == 3 || rc == 4)) && return 1
    [[ -f /var/log/plugins/$ST_PLG_NAME.plg ]] && { say "plugin_remove: still installed: $(tail -3 "$KEEP/plugin.out" | tr '\n' ' ')"; return 1; }
    say "plugin_remove: the office removed (its own remove script ran)"
}

# fixtures beside the data folder (scenarios-cache/fixtures/: base.sh --make sets <data>.base aside) — never in git (the
# repository is public; a copy lies in the briefs folder, resilienz/fixtures/)
_st_cache() { printf '%s/scenarios-cache/%s' "$(dirname "$D")" "$1"; }
_st_fixture() { local f; f=$(_st_cache fixtures)/data-$1.tar; [[ -f $f ]] && printf '%s' "$f"; }
data_fixture() {
    local id=$1 name=$2 f
    f=$(_st_fixture "$name") || { say "needs the data fixture $name (data_fixture_make on USOTest3VM): not on this server"; return 2; }
    office_keep "$id" || return 1
    _st_agent_stop
    rm -rf -- "$D" && mkdir -p "$D" || return 1          # it is in office_keep's tar
    tar -C "$D" -xpf "$f" || return 1
    say "data_fixture: the data folder of $name in place ($(basename "$f")), the agent stopped"
}

# data_fixture_make <name> <tag> — once, on USOTest3VM (never USOPartner): see the header
data_fixture_make() {
    local id=FIXTURE-${1^^}
    # USOTest3VM was the plan, but 1.60's engine (2.44) ends every plan with «Docker does not answer» where Docker is
    # off (2026-10-18) — the fixture is made on Tower; never on USOPartner (host_is knows only the two test VMs)
    host_is tower || host_is test3 || { say "data_fixture_make: on Tower or USOTest3VM only"; return 2; }
    _st_fixture_make "$@" || { say "data_fixture_make: failed — the office put back"; office_back "$id"; return 1; }
}
_st_fixture_make() {
    local name=$1 tag=$2 out st plan d hired=() id=FIXTURE-${1^^}
    plugin_install "$id" "$tag" || return 1
    _st_agent_stop
    rm -rf -- "$D" && mkdir -p "$D" || return 1          # it is in office_keep's tar
    _st_agent_start || { say "data_fixture_make: no agent on a fresh data folder"; return 1; }
    # one by one: a desk still «in training» in that version (Ms. Moverelli in 1.60) is left out
    for d in advisor backup cleanup logs moverelli restore snapshot watchman; do
        php "$SC_DIR/ask.php" office.hire "{\"desks\":[\"$d\"]}" >/dev/null && hired+=("$d")
    done
    [[ " ${hired[*]} " == *" backup "* ]] || { say "data_fixture_make: Mr. Backupsy not hired"; return 1; }
    say "data_fixture_make: hired ${hired[*]}"
    st=$D/unraid-backup/state/setup-status.json
    php "$SC_DIR/ask.php" --wait 60 backup.setup_plan '{}' >/dev/null || return 1
    sleep 2; _st_until 600 jq -e '.running != true and .mode == "plan" and .result != null' "$st" || { say "data_fixture_make: no plan"; return 1; }
    # on a fresh data folder the page's first look starts the plan anew (base.sh knows it): looked at until one is there
    local i
    for ((i = 0; i < 6; i++)); do
        plan=$(php "$SC_DIR/ask.php" --raw --wait 60 backup.setup_get '{}' | jq -c '.plan')
        jq -e '(.P | type) == "object" and (.P | length) > 0' <<<"$plan" >/dev/null 2>&1 && [[ -f $D/unraid-backup/state/setup-plan.json ]] && break
        sleep 3; _st_until 600 jq -e '.running != true and .result != null' "$st"
    done
    jq -e '(.P | type) == "object"' <<<"$plan" >/dev/null 2>&1 || { say "data_fixture_make: no plan to apply"; return 1; }
    out=$(jq -c '{decisions: .P, plan_time: .time}' <<<"$plan")
    php "$SC_DIR/ask.php" --wait 60 backup.setup_apply "$out" >/dev/null || { say "data_fixture_make: apply refused: $(php "$SC_DIR/ask.php" --wait 60 backup.setup_apply "$out" | jq -c .error)"; return 1; }
    sleep 2; _st_until 900 jq -e '.running != true and .mode == "apply" and .result != null' "$st" || { say "data_fixture_make: apply didn't end"; return 1; }
    php "$SC_DIR/ask.php" backup.schedule '{"cron":"30 4 * * *"}' >/dev/null
    php "$SC_DIR/ask.php" restore.drill_set '{"schedule":"weekly"}' >/dev/null
    sleep 3; _st_agent_stop
    mkdir -p "$(_st_cache fixtures)" && tar -C "$D" -cpf "$(_st_cache fixtures)/data-$name.tar" . || return 1
    say "data_fixture_make: $(_st_cache fixtures)/data-$name.tar (setup $(jq -r .result "$st"))"
    office_back "$id"
}

# ------------------------------------------------------------------------------------------- hand-edited files
_st_ini_set() { # <file> <section header> <key> <value> — the key's first line in that section replaced, or added after the header
    awk -v h="$2" -v k="$3" -v v="$4" '
        $0 == h { s = 1; print; next }
        /^\[/ { if (s && !done) { print k " = " v; done = 1 } s = 0 }
        s && !done && $0 ~ "^[[:space:]]*" k "[[:space:]]*=" { print k " = " v; done = 1; next }
        { print }
        END { if (s && !done) print k " = " v }' "$1" > "$1.uso-new" && cat "$1.uso-new" > "$1" && rm -f "$1.uso-new"
}
ini_edit() {
    local id=$1 v=${2,,} f=$UB/settings.ini dir; dir=$(_st_dir "$id")
    [[ -f $f ]] || { say "ini_edit: no settings.ini (Mr. Backupsy not set up)"; return 2; }
    [[ -f $dir/settings.ini ]] || cp -p "$f" "$dir/settings.ini" || return 1
    case $v in
        unknown) _st_ini_set "$f" '[general]' note x ;;
        crlf) sed -i 's/$/\r/' "$f" ;;
        bom) printf '\xEF\xBB\xBF' | cat - "$dir/settings.ini" > "$f" ;;
        dup) awk '$0 == "[general]" { print; s = 1; next } s && /=/ && !d { print; print; d = 1; next } { print }' "$dir/settings.ini" > "$f" ;;
        gone-section) printf '\n[share "uso-gone"]\nmode = kopia\n' >> "$f" ;;
        zero-ret) _st_ini_set "$f" "$(grep -m1 '^\[share "' "$f")" retention '0 0 0' ;;
        preset-bad) _st_ini_set "$f" '[general]' preset_new x ;;
        mode-off-by-hand)
            local s; s=$(awk '/^\[share "/ { h = $0 } h && /^mode = (snapshot|kopia)/ { print h; exit }' "$f")
            [[ -n $s ]] || { say "ini_edit: no share at a backup level"; return 1; }
            _st_ini_set "$f" "$s" mode off; printf '%s\n' "$s" > "$dir/share" ;;
        perms) chmod 666 "$f" ;;
        owner) chown nobody "$f" ;;
        *) say "ini_edit: unknown crlf bom dup gone-section zero-ret preset-bad mode-off-by-hand perms owner, not $v"; return 1 ;;
    esac
    say "ini_edit: settings.ini by hand ($v)"
}
ini_restore() {
    local dir f=$UB/settings.ini; dir=$(_st_dir "$1")
    [[ -f $dir/settings.ini ]] || return 0
    cp -p "$dir/settings.ini" "$f" && chmod "$(stat -c %a "$dir/settings.ini")" "$f" && chown "$(stat -c %u:%g "$dir/settings.ini")" "$f" || return 1
    rm -f "$dir/settings.ini" "$dir/share"
}
mv_ini_edit() {
    local id=$1 f=$D/moverelli/smart_mover.ini dir; dir=$(_st_dir "$id")
    [[ -f $f ]] || { say "needs Ms. Moverelli set up (smart_mover.ini)"; return 2; }
    [[ -f $dir/smart_mover.ini ]] || cp -p "$f" "$dir/smart_mover.ini" || return 1
    awk '$0 == "[GLOBAL]" { print; print "uso_foreign_key=1"; print "mover_bin="; next }
        /^move_when_used_above=/ { print "move_when_used_above=150"; next } { print }' "$dir/smart_mover.ini" > "$f"
    say "mv_ini_edit: smart_mover.ini by hand (move_when_used_above=150, a foreign key, mover_bin=)"
}
mv_ini_restore() { local dir; dir=$(_st_dir "$1"); [[ -f $dir/smart_mover.ini ]] || return 0; cp -p "$dir/smart_mover.ini" "$D/moverelli/smart_mover.ini" && rm -f "$dir/smart_mover.ini"; }

# ------------------------------------------------------------------------------------------------------------ states
_st_unraid() { sed -n 's/^version="\(.*\)"$/\1/p' /etc/unraid-version; }
state_os_73() { [[ $(_st_unraid) == 7.3.* ]] || { say "needs 73: Unraid 7.3.x (this is $(_st_unraid))"; return 2; }; _st_keep_env OS-73 UNRAID="$(_st_unraid)"; }
undo_os_73() { :; }
state_os_74() { [[ $(_st_unraid) == 7.4.* ]] || { say "needs Unraid 7.4.x (this is $(_st_unraid))"; return 2; }; _st_keep_env OS-74 UNRAID="$(_st_unraid)"; }
undo_os_74() { :; }

# IN-FRESH [latest|vX.Y.Z] — removed and installed anew: a fresh office. The remove since 1.99.7 deletes the data folder
# and the flash folder itself; what an older .plg's remove left there goes here (the harness's own files stay)
state_in_fresh() {
    plugin_remove IN-FRESH || return 1
    [[ -e $D ]] && { rm -rf -- "$D" || return 1; }       # it is in office_keep's tar
    find "$ST_PLG_FLASH" -mindepth 1 -maxdepth 1 ! -name scenarios.env ! -name 'scenarios-*' -exec rm -rf -- {} + 2>/dev/null
    plugin_install IN-FRESH "${1:-latest}" || return 1
    _st_keep_env IN-FRESH FRESH=yes
}
undo_in_fresh() { office_back IN-FRESH; }

# IN-UPDATE-PREV [previous|vX.Y.Z] — the release before installed on today's data folder; the flow updates to the tree
# IN-DOWNGRADE  [previous|vX.Y.Z] — the same install, looked at as «an older version on a newer one's data folder»
state_in_update_prev() { plugin_install IN-UPDATE-PREV "${1:-previous}"; }
undo_in_update_prev() { office_back IN-UPDATE-PREV; }
state_in_downgrade() { plugin_install IN-DOWNGRADE "${1:-previous}"; }
undo_in_downgrade() { office_back IN-DOWNGRADE; }

# IN-UPDATE-OLD [1.60] — v1.60.0 installed with its own data folder (the fixture); the flow updates to the tree
# The office's cron file is the flash's, not the fixture's: the base's lines of desks the fixture's office never hired
# (Ms. Moverelli was in training in 1.60, Jack Streamer not hired there) go — such an office never had them, and since
# 1.99.7 the update's step letgo-clear rightly clears them (2026-12-10: INV-SETTINGS red on the base's moverelli line).
# office_keep has the cron file in its flash tar: the undo puts it back.
state_in_update_old() {
    local n=${1:-1.60}
    _st_fixture "$n" >/dev/null || { say "needs the data fixture $n (data_fixture_make on USOTest3VM)"; return 2; }
    plugin_install IN-UPDATE-OLD "v$n.0" && _st_agent_stop && data_fixture IN-UPDATE-OLD "$n" && _st_cron_fixture && _st_agent_start || return 1
    _st_keep_env IN-UPDATE-OLD FIXTURE="$n"
}
# the cron file's job lines of desks the data folder's staff list doesn't hire (agent/lib/letgo.php LETGO_CRON_JOBS; old
# ids as house.php STAFF_MERGED) taken out, said
_st_cron_fixture() {
    local f=$ST_PLG_FLASH/$ST_PLG_NAME.cron hired desk jobs job gone=()
    [[ -f $f ]] || return 0
    hired=" $(jq -r '(.hired // {}) | keys | map(if . == "emby" then "jack" elif . == "whereabouts" then "cleanup" else . end) | join(" ")' "$D/office/staff.json" 2>/dev/null) "
    for desk in backup:backup snapshot:snapshots jack:embycache,gather moverelli:moverelli; do
        [[ $hired == *" ${desk%%:*} "* ]] && continue
        jobs=${desk#*:}
        for job in ${jobs//,/ }; do
            grep -q "job\.sh $job\( \|\$\)" "$f" || continue
            sed -i "/job\.sh $job\( \|\$\)/d" "$f" && gone+=("$job")
        done
    done
    ((${#gone[@]})) || return 0
    /usr/local/sbin/update_cron >/dev/null 2>&1
    say "IN-UPDATE-OLD: the base's schedules of desks the fixture didn't hire taken out of the cron file: ${gone[*]}"
}
undo_in_update_old() { office_back IN-UPDATE-OLD; }

# IN-TAKEOVER — what an old script install left: User Scripts' «unraid-backup» on a schedule, the old snapshot prefix in
# settings.ini, an old @unraidbackup-… snapshot (ZFS only)
state_in_takeover() {
    local dir s ds; dir=$(_st_dir IN-TAKEOVER)
    [[ -f $UB/settings.ini ]] || { say "needs Mr. Backupsy set up"; return 2; }
    _st_plugin_install IN-TAKEOVER user.scripts "$ST_US_PLG" || return 1
    s=$ST_US_DIR/scripts/unraid-backup
    [[ -e $s ]] && { say "IN-TAKEOVER: $s exists"; return 1; }
    printf '%s\n' "$s" > "$dir/us.script"
    [[ -f $ST_US_DIR/schedule.json ]] && cp -p "$ST_US_DIR/schedule.json" "$dir/schedule.json" || printf 'none\n' > "$dir/schedule.none"
    mkdir -p "$s" && printf '#!/bin/bash\n#arrayStarted=true\nexec /mnt/user/appdata/unraid-backup/backup.sh "$@"\n' > "$s/script" && printf 'unraid-backup\n' > "$s/name" || return 1
    jq -n --arg k "$s/script" '{($k): {script: $k, frequency: "custom", id: "schedule1", custom: "0 3 * * *"}}' \
        | jq -s 'add' "$( [[ -f $ST_US_DIR/schedule.json ]] && echo "$ST_US_DIR/schedule.json" || echo /dev/null)" - \
        > "$ST_US_DIR/schedule.json.uso-new" && mv "$ST_US_DIR/schedule.json.uso-new" "$ST_US_DIR/schedule.json" || return 1
    cp -p "$UB/settings.ini" "$dir/settings.ini" && _st_ini_set "$UB/settings.ini" '[general]' snap_prefix unraidbackup- || return 1
    ds=$(zfs list -H -o name /mnt/cache/appdata 2>/dev/null)
    if [[ -n $ds ]]; then zfs snapshot "$ds@unraidbackup-20260101-0300" && printf '%s\n' "$ds@unraidbackup-20260101-0300" > "$dir/snap"
    else say "IN-TAKEOVER: no ZFS appdata here — no old snapshot"; fi
    _st_keep_env IN-TAKEOVER SCRIPT=unraid-backup SNAP_PREFIX=unraidbackup- OLD_SNAPSHOT="$(cat "$dir/snap" 2>/dev/null)"
}
undo_in_takeover() {
    local dir; dir=$(_st_dir IN-TAKEOVER)
    [[ -f $dir/snap ]] && { zfs destroy "$(cat "$dir/snap")" 2>/dev/null; zfs list -H -t snapshot "$(cat "$dir/snap")" >/dev/null 2>&1 || rm -f "$dir/snap"; }
    [[ -f $dir/settings.ini ]] && { cp -p "$dir/settings.ini" "$UB/settings.ini" && rm -f "$dir/settings.ini"; }
    userscript_mover_remove IN-TAKEOVER
}

# IN-HANDEDIT-<VARIANT> — settings.ini changed by hand (ini_edit's variants)
for _v in unknown crlf bom dup gone-section zero-ret preset-bad mode-off-by-hand perms owner; do
    _f=${_v//-/_}
    eval "state_in_handedit_$_f() { ini_edit IN-HANDEDIT-${_v^^} $_v && _st_keep_env IN-HANDEDIT-${_v^^} VARIANT=$_v; }"
    eval "undo_in_handedit_$_f() { ini_restore IN-HANDEDIT-${_v^^}; }"
done
unset _v _f

state_in_ini_missing() {
    local dir; dir=$(_st_dir IN-INI-MISSING)
    [[ -f $UB/settings.ini ]] || { say "needs Mr. Backupsy set up"; return 2; }
    mv -- "$UB/settings.ini" "$dir/settings.ini" && _st_keep_env IN-INI-MISSING SETTINGS=missing
}
undo_in_ini_missing() { local dir; dir=$(_st_dir IN-INI-MISSING); [[ -f $dir/settings.ini ]] || return 0; mv -- "$dir/settings.ini" "$UB/settings.ini"; }

state_in_moverelli_ini_handedit() { mv_ini_edit IN-MOVERELLI-INI-HANDEDIT && _st_keep_env IN-MOVERELLI-INI-HANDEDIT X=150 FOREIGN=uso_foreign_key MOVER_BIN=empty; }
undo_in_moverelli_ini_handedit() { mv_ini_restore IN-MOVERELLI-INI-HANDEDIT; }

#!/bin/bash
###############################################################################
# unraid-backup - setup.sh                        Version 2.99.12 - 2026-12-24
#   2.99.12 --apply writes decisions, no proposals: a share or VM that is new and named by no decision stays new - no section is
#        written, said once (hints share_open, vm_open). Up to 2.99.11 it was taken in as setup.sh would propose it, a share offsite
#        too: one made after the plan, and one the user had left out in the office's dialog. A share that goes offsite for the first
#        time: the folders of such a new app or VM are not recorded with the others (share_open_dirs; a share that went there
#        before loses none). A Nextcloud set up before whose occ doesn't answer (paused, just starting) keeps its settings. The
#        live test's error names the restart
#   2.99.11 Names and numbers are checked when they are read (lib/common.sh num_of, cfg_num)
#   2.99.10 A dataset inside a VM's own one stays here when the VM goes to a partner: a hint (partner_child_left_vm)
#   2.99.9 A repository Kopia knows but can't reach is said so (plan kopia.problem unreachable, message kopia_unreachable, --orphans
#        kopia_unreachable) - up to 2.99.8 «not connected, connect in the KopiaUI». The plan's containers[].db_dir: the app folder
#        that is a database's data folder, where backup.sh writes no package
#   2.99.8 No change here (a rule with a pool's name is warned of for apps and VMs too: lib/common.sh, lib/files.sh)
#   2.99.7 No change here (the room kept free on a USB disk in Kopia mode: backup.sh, lib/common.sh)
#   2.99.6 No change here (unencrypted copies: lib/files.sh, lib/common.sh)
#   2.99.5 The setup of several targets (2.99.4 below) with 1.99.16's 2.87.7 in it
#   2.99.4 The setup of several targets (2.99.3 below) with 1.99.14's 2.87.6 in it
#   2.99.3 No change here (unencrypted copies: lib/files.sh)
#   2.99.2 No change here (unencrypted copies: lib/files.sh)
#   2.99.1 No change here (unencrypted copies: lib/common.sh)
#   2.99 No change here (unencrypted copies: backup.sh)
#   2.98 No change here (unencrypted copies: backup.sh)
#   2.97 No change here (unencrypted copies: backup.sh)
#   2.96 The setup of several targets (2.95 below) with 1.99.12's 2.87.5 in it (no change here)
#   2.95 The setup of several targets (2.94 below) with 1.99.9's 2.87.4 in it: the old sources with their newest copy and the
#        Container Path so far (kopia.old_root) are «main»'s repository's alone - an extra target's sources are not listed
#   2.94 The setup of several targets (2.87 to 2.93 below) on 1.99.8's 2.87.3 (parts, rules read one way, what never goes to Kopia)
#   2.93 The plan, Apply and --check know the extra targets before they look for missing parts (setup_targets)
#   2.92 An unencrypted USB disk alone takes the shares in mode kopia too (kopia_copies)
#   2.91 No change here (backup.sh: a USB target's disk gone while Kopia uploads ends that upload)
#   2.90 The backup place's Kopia policy leaves out this server's working data (lib/common.sh kopia_place_rules, through
#        kopia_want_ignores): Mr. Restori's restore folder in the office's share
#   2.89 Something takes Kopia copies = «main» on OR a Kopia target in targets.ini (kopia_copies: whole, or waiting for
#        its repository): a server with a USB disk alone keeps its shares in mode kopia (never demoted to snapshot «Kopia
#        off»), offers k in the share table, keeps their folder lists and warns about a backup place that doesn't go there.
#        «main»'s own places (its container, policies, old sources) stay «main»'s alone
#   2.88 No change here (backup.sh: a USB disk as an extra target in Kopia mode)
#   2.87 Kopia's direct snapshot lists carry the context's config argument (lib/common.sh KOPIA_CFG_ARGS - «main»: none);
#        snap_prefix uso-usb- is refused (the USB targets' copies). The extra targets (targets.ini) are the run's alone
#   (2.87 to 2.99 above were never released: engines of the branch that led to 2.99.3. The 2.87.x from here on are 1.99.4's to 1.99.14's)
#   2.87.7 Nothing here (backup.sh).
#   2.87.6 The newest copy of a source (the plan's sources and old sources, --orphans) is its newest complete snapshot; one whose
#        upload broke off is known by the field Kopia writes (`incomplete`) and no longer passes for it.
#   2.87.5 No change here (backup.sh: the base of a partner's incremental send).
#   2.87.4 The plan's old sources carry the size and files of their newest complete snapshot (bytes, files) and the plan the
#        Container Path the repository's sources of this identity were made under (kopia.old_root, only by sources provably
#        the office's) - also without a mapping, whose help in the terminal proposes it; a source that
#        goes on its newest one too; what a snapshot of the flash does is said only when /boot is on ZFS. Each share's size in
#        bytes (shares[].bytes, .logical - uncompressed; gb stays): under 1 GB it was 0. kopia_volumes only where Kopia's own
#        files (its config, a repository) lie in an anonymous volume
#   2.87.3 Parts (lib/parts.sh) as backup.sh; the check and Apply leave the rules for what never goes to Kopia on <mount_root>
#   2.87.2 A dataset the notes know with another one mounted on top of it is missing (part_covered, lib/parts.sh); a rule is read
#        from the share's top only (lib/common.sh rule_for_layout); «ZFS did not name all datasets» names the pool zfs names, else
#        none (zfs_silent_some); the check says a rule that leaves the flash's or libvirt's archive out of the place's offsite copy
#   2.87.1 No change here (backup.sh: several shares in the root dataset of the same pool)
#   2.87 A share of which a part is missing now (a dataset locked or not mounted, a pool or disk away, lib/parts.sh) keeps
#        its entry as it is: the setup says what is missing, Apply doesn't write what is left as where the share lies
#   2.86.3 A VM whose folder is a btrfs subvolume is said (vms[].unheld, vm_no_snapshot_subvol); what is proposed for it stays. The check
#        says it, and a rule that also fits the name of a pool or disk (see backup.sh)
#   2.86.2 The backup place's Kopia policy no longer leaves out the packages of apps and VMs with a source of their own
#        (lib/common.sh kopia_derived_ignores), only what a rule leaves out of them (place_pkg_rules)
#   2.86.1 The Kopia policies it writes carry the ignore rules in the shape the source needs (lib/common.sh
#        kopia_want_ignores -> rule_for_layout: one per base for a share that is one subfolder per base); settings.ini
#        keeps them relative to the share. (backup.sh: a decided folder's note is kept until its rule is off the policy)
#   2.86 No change here (backup.sh: a run that waited for a live fetch of the office's Jack Streamer says so)
#   2.85 No change here (backup.sh: a stop ends the future-files find and removes the run's files in /tmp; a run's warning keyed on its item codes)
#   2.84 The flash's Kopia policy carries what never leaves the flash (lib/common.sh FLASH_NEVER, kopia_want_ignores flash)
#   2.83 No change here (backup.sh: the run's notification names its coded warnings and errors)
#   2.82 An Apply that brings back what an aborted run left says its warnings in the office's words too (lib/common.sh
#        warn_as -> ub_msg_as: level warn with a code, step environment) - Docker or libvirt silent, a Nextcloud gone, not
#        running or without occ, containers not ready in time, all of it back after an aborted run
#   2.81 An Apply that brings back what an aborted run left says what didn't come back in the office's words (lib/common.sh
#        err_as -> ub_msg_as: setup-status.json messages at level error with a code, step environment) - up to 2.80
#        counted as an error without a word
#   2.80 Nothing new in the setup (lib/notifygate.sh: a run's very same failure within 20 h counted)
#   2.79 Nothing new in the setup (backup.sh: an emptied repository behind Kopia's cache)
#   2.77 Nothing new in the setup (backup.sh: the partner's total rate measured in milliseconds)
#   2.76 What goes to a partner is asked per partner: a VM's or app's own dataset in a share stays here when its unit
#        doesn't take it there (the VM or app not ticked for that partner, or the app's second dataset) - partner_left
#        names it with owner (vm:<n> | app:<n>), hint partner_child_left_owner (up to 2.75 left off silently); a dataset
#        inside an app's own one is the app's (hint partner_child_left_app), never «of no app or VM» of its share
#   2.75 An [app "<name>"] section with folder alone (the app's own dataset in a share going to a partner, the app at
#        another level) is written and kept - up to 2.74 only with kopia = yes or a partner, so the office's folder never
#        landed and its Apply list showed it after every Apply (backup.sh: Docker switched off is docker_off, a warning)
#   2.74 A share with a child dataset that is no unit of its own (no VM's, no app's - also by Docker's binds) is
#        partner_ok: the plan's shares[] and place carry partner_left [{dataset, folder}], a hint per child and partner
#        (partner_child_left_share / partner_child_left_place); partner_why children is no longer given
#   2.73 Nothing new in the setup (backup.sh: several datasets to a partner at once while that moves clearly more)
#   2.72 Nothing new in the setup (lib/common.sh: partner_addr - the run takes a partner's address from pairs.json)
#   2.71 Nothing new in the setup (lib/common.sh: partner_ssh_cmd and the office's USO network)
#   2.70 Nothing new in the setup (backup.sh: status.json "order", the office's order with its mover run)
#   2.69 The plan says three things it kept quiet about: a share Unraid deleted whose dataset only its snapshots keep
#        (warning share_deleted_snapshots {share, datasets, snapshots} with the way: its snapshots deleted, then the share
#        in Unraid again - the runs leave it out, the setup changes nothing of it); an app to be stopped whose folders
#        lie on a pool with almost no room (pool_low_space {pool, free_h, size_h, floor_h, apps, n}; it is still stopped,
#        as backup.sh says why); Kopia's own container keeping paths in anonymous Docker volumes - a re-made container
#        gets new empty ones (kopia_volumes {app, paths, n}; none when they are bound).
#   2.68 No change here (the engine's version: backup.sh's upload stall watchdog, Kopia's reads limited to UB_KOPIA_TIMEOUT, --kopia-watch)
#   2.67 A Kopia step that ran into its time limit is ended inside the container too (ub_exec_end) and said once as the
#        error kopia_silent {seconds}: the policies this Apply wanted are not set, the Kopia steps after it are not tried
#        (each would wait as long) - settings.ini stays written, the next Apply tries again. A policy look or change has
#        a limit of its own, UB_KOPIA_POLICY_TIMEOUT (120 s). An Apply that wrote settings.ini but met an error ends with
#        the result «errors» (up to 2.66 «ok»).
#   2.66 settings.ini saved with a UTF-8 byte order mark is read (the BOM read away - up to 2.65 «line 1: not understood»).
#        A key of one value given twice: the last counts, as bash's source reads it - said once (hint settings_key_twice,
#        or warning settings_key_differ naming the value dropped), Apply writes it once (up to 2.65 setup_bad_decisions).
#        A share whose config names a pool that isn't there: warning share_pool_missing {share, pool}.
#        Kopia's container gone is kept in settings.ini and said (warning kopia_container_gone {name}, Kopia's problem
#        container_gone) - up to 2.65 an unchanged Apply cleared it; with Docker switched off it stays as stored too.
#        A User Script that starts this engine on a schedule of its own: warning user_script_old_backup {script, schedule}
#        (unscheduled: hint user_script_old_idle) - looked at in every plan, no longer only at Apply.
#        Docker asked with a time limit (ub_docker_answers, 20 s): a hung Docker ends the look with docker_silent at once,
#        and every docker call has one (docker() in lib/common.sh). Kopia connected but unable to reach its repository is
#        drift kopia_unreachable (lib/common.sh), no longer «not connected».
#   2.65 A share config without a root anywhere that Unraid no longer lists (shares.ini; its roots gone, e.g. after Unraid
#        renamed it) is no share: never proposed (up to 2.64 «still empty», Kopia), one in settings.ini is gone (why gone)
#   2.64 Unraid's VM service switched off: every stored [vm] section stays exactly as stored (vms_off_keep) - up to 2.63
#        step_vms returned before the [vm] keys reached the proposals and Apply dropped mode, prepare and retention of
#        every VM. Said once as a hint vm_service_off_kept {n}.
#        The same for Docker switched off (2.54): the [docker] lists, dumps and Nextclouds stay as stored (docker_off_keep,
#        hint docker_off_kept) - up to 2.63 Apply dropped them and every container came back «new».
#   2.63 No change here (the engine's version: backup.sh's btrfs emergency brake says what it did, in codes)
#   2.62 No change here (the engine's version: backup.sh goes on when Nextcloud's data folder is readable by others)
#   2.61 No change here (the engine's version: backup.sh never writes .uso-backup into a database's data folder)
#   2.60 Whether an app, a database, a Nextcloud or a VM runs right now never changes what is stored for it: a Nextcloud
#        set up before whose container is stopped keeps its [nextcloud] section as it is (preexisting_maintenance, the
#        same-instance line from settings.ini), the plan lists it with running false, Apply writes it again; a stopped
#        database's dump and a stopped VM's freeze stay too. What needs it running (occ, the dump's access test, the guest
#        agent) is not checked - said once per unit as a hint (stopped_kept {name}). A container that is gone drops out as
#        before. The plan carries known_keys (every settings.ini key some part of the engine knows, per section type).
#        A Compose stack brought down (no container left) whose project the Compose Manager still has is stopped, not
#        gone: its [app] section, dumps, Nextclouds and its containers in [docker] no_stop/skip/known stay as stored (by
#        container_name or <project>-<service>-<n>), said once for the stack; gone only with its project gone too
#   2.59 --orphans also lists the office's own sources of units that are still there but no longer at a Kopia level in
#        settings.ini (an app or VM kopia = no, a share not mode = kopia, the flash not mode = snapshot): only their older
#        snapshots lie in Kopia - each source with why gone | not_offsite; --orphans-delete takes both, listing anew right
#        then (a unit set back to Kopia meanwhile is refused). The plan's old sources (kopia.sources, state orphan) carry
#        kind, name, why (gone | not_offsite | unknown | other), snapshots and the newest one's start for the page's words
#   2.58 Every OK and error line a plan, an apply or a forget records has a code and its params (the helpers ok_as/
#        bad_as, as the hints and warnings since 2.39): the office says them in its own words; the terminal and the log
#        keep the English
#   2.57 No change here (the engine's version: backup.sh writes an app's package only inside the appdata place)
#   2.56 No change here (the engine's version: backup.sh holds the Kopia step of a repository suddenly empty, --kopia-lock)
#   2.55 A share where no snapshot is possible is never proposed «local» (off, why no_snapshots); one set to local
#        there is warned about (share_no_snapshots)
#   2.54 Docker switched off is no error: hint docker_off, no apps, the plan's docker_service false, Kopia's part skipped
#        (problem docker_off - it runs in a container); Docker switched on but silent still fails the setup
#   2.53 --orphans-delete counts the repository's snapshots anew after deleting (state/kopia-count.json, lib/common.sh
#        kopia_count_save): what the office deleted is never taken for a repository someone emptied
#   2.52 No change here (the engine's version: the notifications in the office's language, lib/common.sh ub_tell)
#   2.51 --orphans lists the office's own Kopia sources whose share, app or VM is gone (state/kopia-orphans.json: per
#        source its snapshots, the newest one's size and date); --orphans-delete=<file> deletes those of a JSON list
#        that are offered right then (kopia snapshot delete --all-snapshots-for-source), nothing else. Behind the lock
#   2.50 Refuses to write «0 0 0» local snapshots for what goes to a partner office (cfg_validate, the same as a run)
#   2.49 UB_DATA and settings.ini must be root's own (ub_data_trusted) - else refused before anything is read or written
#   2.48 No change here (the engine's version: backup.sh's review fixes)
#   2.47 A gone partner paired anew is also found by its name when neither its address nor a host key matches (exactly
#        one current pair of that name - a partner office reinstalled under a new address); hint partner_anew as before
#   2.46 No change here (the engine's version: backup.sh says the partner's warnings at once)
#   2.45 Apps whose folder is a dataset of its own take a partner level ([app] partner = <id>, kept only for such an
#        app - partner_cannot_app / partner_off_app otherwise; the [app] section written for it, folder listed).
#        A partner no longer paired at the Team Lead whose address - or one of whose host keys (partner/ended.json) -
#        a current pair has was paired anew: its units go to that pair (hint partner_anew); without a match they go
#        as before (partner_gone)
#   2.42 Partner offices, simple: the pairs' unit lists are gone (the Team Lead only pairs; the partner's door takes
#        any unit up to its quota) - a unit that is a dataset of its own is partner_ok whatever the pairs say, no
#        not_agreed, no place_not_agreed; the partner line comes from the level in Mr. Backupsy's setup («local +
#        partner»); preset_new takes partner and kopia_partner too; partner_pairs_load reads a pairs.json with or
#        without send.units
#   2.41 (backup.sh only: every drift note carries a code and its parameters for the office)
#   2.40 An [app "<name>"] section whose app is gone (no container of that name or Compose project any more, Docker
#        answering) is removed like a gone share's entry: never carried into the proposals, said once (hint app_gone);
#        the plan lists every [app] section of settings.ini as apps[] {name, gone, keys} for the office
#   2.39 Every hint and warning the office can show carries a code and params (hint_as, wrn_as, wrn_code): the office
#        says them in its own words and languages; the English text stays beside them, in the terminal and the log.
#        A second line of a message has the code `more`. The Docker volumes warning names each volume with its path
#        in the container (docker_volumes {app, volumes: [{name, target}]}). Nothing else changed
#   2.38 A new folder of an app/VM share whose app or VM was set up before and is only local is not waiting: it stays
#        local with it (not in the plan's waiting, left out of the share's Kopia policy as before - KEPT_RULES)
#   2.37 kopia_known is recorded only for the shares Unraid names for app configs and VMs (docker.cfg
#        DOCKER_APP_CONFIG_PATH, domain.cfg DOMAINDIR): a data share's new folders go with the share, so nothing is
#        proposed there (a record from up to 2.36 stays as it is - never a change of its own); there a new folder of
#        an app or VM going to Kopia is not waiting either. The plan carries per share app_share (["docker"] /
#        ["vm"] / null)
#   2.36 Ms. Dustdevil's storeroom is a hidden folder (.UnraidSecretaryOffice-trash): the plan adds it to [kopia] ignore
#        beside the old name (_UnraidSecretaryOffice-trash), which stays left out
#   2.35 cfg_list/plist readers no longer cut the pipe (plist_add, ignored_rel and co. read a $( ) of the list): under
#        pipefail a value found could count as missing and be added twice; the run keeps a unit kept by two partners
#   2.34 The «not agreed» hints go out as codes the office translates (messages[] `code` not_agreed_share|_vm|_place
#        with `params` name, partner, host; place_not_agreed with host) and name the server as Unraid does (ident.cfg NAME, ub_host_name) - not
#        settings.ini's [general] server, which keeps the name the setup was first made under
#   2.33 The backup place's share is the unit `place` for a partner: its row in the plan takes the agreement of
#        `place` (pairs.json send.units), not of `share:<its name>` - up to 2.32 it said partner_ok false,
#        partner_why not_agreed although the place was agreed and the run sent it
#   2.32 The plan names Unraid's syslog share every time: per share `syslog: true` when it is the folder Unraid's
#        syslog server writes into (rsyslog.cfg local_server + server_folder, syslog_share()) - also once the share
#        is in settings.ini and its why is `previous` (up to 2.31 only the first plan said `why syslog`, so Mr.
#        Backupsy's default «everything local» would have switched it on again)
#   2.31 Mr. Backupsy's default for new things: [general] preset_new = auto (default: my proposals, new things
#        wait for a decision) | local | kopia - taken from the decisions (general|preset_new), written only
#        when it is not auto or was there before, carried by the plan (preset_new, and in P); a value it
#        doesn't know counts as auto. Only the office applies it (to what is new, when it fills its draft):
#        this setup proposes as before, also with --yes, and backup.sh never reads it. --forget drops it
#        with settings.ini
#   2.30 Sleeping pools: an SSD in standby is never asleep (ub_asleep_load: spundown AND rotational) - the plan's
#        pool_asleep / asleep_bases follow it
#   2.29 Partner offices: a unit that is a dataset of its own but not among what the partner agreed to keep
#        (pairs.json send.units) is partner_ok false, partner_why not_agreed in the plan, with a hint to ask
#        at the Team Lead («Change what <host> sends…»); its partner stays in the unit's key (settings.ini
#        unchanged) - the run skips it until the partner agrees, then it goes along by itself
#   2.28 Sleeping pools: [general] asleep_pools = wake (default) | skip - asked with the snapshots, taken from
#        the decisions (general|asleep_pools), written only when it is skip or was there before (so nothing
#        changes for an install that never chose). The plan carries asleep_pools and per share and VM
#        pool_asleep / asleep_bases: what sleeps right now (disks.ini, nothing woken)
#   2.27 Partner offices: the [partner "<id>"] sections come from the Team Lead's pairs (data/partner/
#        pairs.json - the pairs this office sends to; without the file they stay as settings.ini has
#        them), the units' keys ([share|vm] partner = <id>, [general] partner_place = <id>) from the
#        decisions, kept only for a partner that exists and a unit that is one dataset of its own. The
#        plan lists partners[] (never connects) and per share/VM partner, partner_ok, partner_why;
#        --forget keeps the [partner] sections for the next setup (state/partners-kept.ini).
#   2.26 The plan carries per VM what its disk files take (bytes, allocated blocks) and what they are
#        (apparent: a sparse vdisk's full virtual size - what Kopia reads at a first upload, holes as
#        zeros); backup.sh orders the VMs' Kopia sources by the latter.
#   2.25 (backup.sh only: --recover brings back what an interrupted run left right after the array
#        start; the Kopia phase goes small and important first. Here too: an interrupted run's notes
#        keep exactly what didn't come back - Docker or libvirt silent, a container or VM that doesn't
#        start, a Nextcloud whose container doesn't run -, its containers start network first, then
#        databases, then apps, a warning names what didn't come back; with the VM service off the VMs'
#        note goes; the notifications take turns with the office's)
#   2.24 (backup.sh only: a run notices the array being stopped and ends at once, cleanly; the
#        notes of an interrupted run are never acted on while the array is being stopped - here too)
#   2.23 (backup.sh only: the btrfs emergency brake scales with the disk)
#   2.22 (backup.sh only: VMs with prepare = shutdown go down before anything stops - the apps no
#        longer wait for them)
#   2.21 New things stay local and keep running until you decide: per share that goes to Kopia the
#        top-level folders that exist are recorded as kopia_known (the first time all of them, later
#        what was known plus what you send to Kopia; a share with a sleeping disk gets its first record
#        at a later setup); a folder neither known nor left out is new and waits - the plan lists it per
#        share (waiting), a terminal asks (local + Kopia / only local / later). A container that is not in
#        [docker] known is proposed to keep running, a VM without a [vm] section not to be held
#        (prepare none). Kopia's policies leave the waiting folders out
#   2.20 Names: the default snapshot prefix is uso-backup-; a settings.ini with the old default
#        unraidbackup- gets the new one proposed (a normal change), a prefix of the user's own stays.
#        A prefix may join words with - (uso-backup-), never begin with uso-plan- (Ms. Snapshotini's).
#        The Kopia container path shown for new setups is /uso
#   2.20 Notes itself as the lock's holder in state/lock-holder.json while it runs (a backup run that
#        finds the lock busy says why it was skipped); when the lock is busy it names who holds it,
#        exit code 75
#   2.19 [app "<name>"] and [vm "<name>"] kopia = yes, folder, kopia_retention, kopia_ignore: apps and VMs
#        with a Kopia source of their own (backup.sh); their policies are written and compared like the
#        shares' (kind app / vm), the shares leave their parts out. With --apply only the decisions
#        count for them. The plan names per container the media server (media), Kopia rules to offer for
#        caches, transcodes, logs and Immich's thumbnails (offers), and where Nextcloud and Immich keep
#        their files (data)
#   2.18 The backup place holds a package per app and VM (backup.sh); its share keeps their history
#        in snapshots: proposed as at least a local snapshot, never off (why code backup_place), a
#        warning when it can't take snapshots. keep_runs is no longer written (old files: ignored)
#   2.17 --forget: start the setup anew - settings.ini, the office's decisions and the
#        last plan go to state/reset-<time>/; nothing backed up is touched. The share domains
#        is proposed as a local snapshot (VMs are held for it since 2.16), not as off. The plan
#        lists the shares each container binds (containers[].binds); [docker] skip = apps not
#        backed up on purpose (keep running like no_stop)
#   2.16 VMs: [vm "<name>"] prepare = freeze | pause | shutdown | none for the seconds of the
#        snapshot (released right after the snapshot that holds their disks), mode = off and an own
#        retention for VMs in a dataset of their own; the libvirt archive after the VMs are held
#   2.15 Also part of the office's Unraid plugin: code in RAM, data from the plugin's DATA_DIR,
#        the nightly run scheduled by the plugin's cron file instead of User Scripts.
#   2.14 The whole script is one { ... } block: bash reads it completely before it
#        starts, so replacing the file while it runs no longer breaks the run
#   2.14 Nothing of ours directly in /mnt: mount_root and view_root under
#        /mnt/addons/UnraidSecretaryOffice; in the office's share UnraidSecretaryOffice the
#        dumps go to backup/; a changed backup place is moved by the next run
#   2.13 Messages and comments in English; questions take y/n (j still counts as yes),
#        deleting an old Kopia source is confirmed with DELETE
#   2.12 Backup place (general|dumps_share): a share of its own proposed and checked,
#        without a valid place settings.ini is not written
#   2.11 User Scripts entry unraid-secretary-office_backup (the old name is moved)
#        The office's containers always keep running during the backup (like Kopia)
#   2.10 The VM configuration (libvirt.img) is proposed as an archive
#   2.9  New shares of unknown size (not measured, no ZFS) are only
#        proposed as local, no longer for Kopia without asking; snapshot
#        prefix default "unraidbackup-"; media servers (Emby, Jellyfin, Plex)
#        are proposed to keep running
#   2.8  (backup.sh only: pause apps before the dumps)
#   2.7  --plan / --apply for Mr. Backupsy's setup assistant: proposals
#        with reason codes as JSON, decisions back as JSON,
#        progress in state/setup-status.json
#   2.6  Part of the Unraid Secretary Office: data in <office>/data/unraid-backup
#   2.5  (backup.sh only: status files for other programs)
#   2.4  More readable output: steps as a coloured bar, tables with
#        a header and every second row slightly shaded (UB_STRIPES),
#        questions highlighted; Nextcloud from several containers (app + cron)
#        is recognised as one instance and asked about only once
#   2.3  Fix "gone_by_id: bad array subscript" for shares without data; Time
#        Machine also detected by name and container; container data (appdata)
#        is not switched off because of its size; column "location" shorter
#   2.2  General version without server-specific leftovers; Time Machine
#        shares are detected; a snapshot prefix of its own "ub-"
#   2.1  Kopia optional (step 3, explained), mount_root is created,
#        databases in containers and Compose stacks, MongoDB
#   2.0  First version
#
# Checks the server, makes proposals and, after asking, writes them to
# settings.ini. Kopia (encrypted offsite backup) is optional; if
# wanted, setup.sh sets it up: checks the container mapping,
# mount propagation and repository, sets the policies and retires old
# sources. Runs in a terminal (SSH or Unraid's web terminal), not
# through User Scripts - there is no input there.
#
# Run it again whenever backup.sh reports drift: the existing
# decisions in settings.ini are then the defaults, only what changed
# is new.
#
# USAGE
#   bash /usr/local/emhttp/plugins/unraid-secretary-office/backup/setup.sh [option]
#
# VARIANTS (environment variable - the option after it is a shortcut)
#   UB_SETUP=interactive          check everything, ask, write (default)
#   UB_SETUP=check     --check    only check and report, write nothing
#   UB_SETUP=kopia     --kopia    only the Kopia part with the existing
#                                 settings.ini (align the policies)
#   UB_SETUP=plan      --plan     like --yes, but writes nothing: all proposals,
#                                 reasons and check results go to
#                                 state/setup-plan.json (for Mr. Backupsy)
#   UB_SETUP=apply     --apply=<file>  lay decisions (JSON: settings.ini key
#                                 as in setup-plan.json -> value) over the current
#                                 values, then check and write like --yes
#                                 Both write their progress to
#                                 state/setup-status.json
#   UB_SETUP=forget    --forget   start anew: settings.ini, the office's decisions
#                                 and the last plan go to state/reset-<time>/
#                                 (asks first; with --yes without asking). Snapshots,
#                                 dumps, Kopia and the history stay. Progress also
#                                 to state/setup-status.json
#   UB_YES=1           --yes      take all proposals without asking
#                                 (also together with --kopia; never deletes Kopia sources)
#   UB_EXPLAIN=0                  leave out the explanations for each step
#                                 (default 1 = explain everything)
#   UB_SIZE_TIMEOUT=120           seconds per share for measuring the size
#                                 (du); 0 = do not measure
#   UB_SETTINGS=/path/settings.ini  another settings file
#   UB_STRIPES=auto               table rows alternately slightly shaded;
#                                 auto asks the terminal for its back-
#                                 ground, dark / light set it, off = none
#   Example: UB_SETUP=check bash /usr/local/emhttp/plugins/unraid-secretary-office/backup/setup.sh
#
# What setup.sh NEVER does: change container templates, connect Kopia to a
# repository, delete snapshots or data (unless you expressly confirm
# deleting an old Kopia source with DELETE).
###############################################################################

# One block up to the end: bash parses all of it before running any of it. A run
# takes hours - without the block bash would read on from a file replaced meanwhile.
# (lib/common.sh is safe anyway: "source" reads a file completely.)
{

set -uo pipefail

# shellcheck source=lib/common.sh
source "$(dirname "$(readlink -f "$0")")/lib/common.sh" \
    || { echo "lib/common.sh is missing next to setup.sh"; exit 1; }

usage() { awk 'NR>1 && /^#+$/ {next} NR>1 && /^#/ {sub(/^# ?/,""); print; next} NR>1 {exit}' "$0"; }

for a in "$@"; do
    case "$a" in
        --check) UB_SETUP="check" ;;
        --kopia) UB_SETUP="kopia" ;;
        --plan)  UB_SETUP="plan" ;;
        --apply=*) UB_SETUP="apply"; UB_DECISIONS="${a#--apply=}" ;;
        --forget) UB_SETUP="forget" ;;
        --orphans) UB_SETUP="orphans" ;;
        --orphans-delete=*) UB_SETUP="orphans_delete"; UB_ORPHANS="${a#--orphans-delete=}" ;;
        --yes)   UB_YES=1 ;;
        -h|--help) usage; exit 0 ;;
        *) echo "Unknown option: $a  (see --help)"; exit 2 ;;
    esac
done
MODE="${UB_SETUP:-interactive}"
YES="${UB_YES:-0}"
[[ "$MODE" == "auto" || "$MODE" == "plan" || "$MODE" == "apply" || "$MODE" == "orphans" || "$MODE" == "orphans_delete" ]] && YES=1
[[ "$MODE" == "interactive" && "$YES" == "1" ]] && MODE="auto"
case "$MODE" in interactive|check|kopia|auto|plan|apply|forget|orphans|orphans_delete) ;; *) echo "UB_SETUP=$MODE is unknown"; exit 2 ;; esac
SIZE_TIMEOUT="${UB_SIZE_TIMEOUT:-120}"
EXPLAIN="${UB_EXPLAIN:-1}"

if [[ "$YES" != "1" && ( "$MODE" == "interactive" || "$MODE" == "kopia" || "$MODE" == "forget" ) ]] && ! [[ -r /dev/tty && -t 1 ]]; then
    echo "No terminal - setup.sh needs input. Without questions: --yes, only checking: --check"
    exit 2
fi
[[ $EUID -eq 0 ]] || { echo "Please run as root."; exit 1; }
ub_data_trusted || ub_untrusted_refuse     # 2.49: nothing read or written in a folder others can write or replace
ub_data_dirs || { echo "Cannot create folders in $UB_DATA"; exit 1; }
TS="$(date +%Y%m%d-%H%M)"
LOG_FILE="$UB_LOGS/setup-$(date +%Y%m%d-%H%M%S).log"     # 2.45: a plan and an apply in the same minute: two logs
# its own logs are kept like the runs' (2026-10-09: they were never cleared - 86 in a week on a real server): the newest
# UB_KEEP_SETUP_LOGS (30), oldest first out; never the one this run is about to write
ls -1 "$UB_LOGS"/setup-*.log 2>/dev/null | LC_ALL=C sort | head -n -"${UB_KEEP_SETUP_LOGS:-30}" | while IFS= read -r old; do
    [[ "$old" == "$LOG_FILE" ]] || rm -f -- "$old"
done

##############################################################################
# Output and input
##############################################################################
# Ask the terminal for its background colour (OSC 11) -> light | dark | empty
# if the terminal does not answer. That way the table stripes stay equally
# subtle on light and dark backgrounds.
term_bg() {
    local old reply="" r g b
    old="$(stty -g </dev/tty 2>/dev/null)" || return 0
    stty -echo -icanon min 1 time 0 </dev/tty 2>/dev/null
    printf '\e]11;?\a' >/dev/tty
    IFS= read -r -d $'\a' -t 0.5 reply </dev/tty
    stty "$old" </dev/tty 2>/dev/null
    [[ "$reply" =~ rgb:([0-9a-fA-F]{2})[0-9a-fA-F]*/([0-9a-fA-F]{2})[0-9a-fA-F]*/([0-9a-fA-F]{2}) ]] || return 0
    r=$((16#${BASH_REMATCH[1]})); g=$((16#${BASH_REMATCH[2]})); b=$((16#${BASH_REMATCH[3]}))
    if (( r*299 + g*587 + b*114 > 128000 )); then echo light; else echo dark; fi
}

C_B=""; C_G=""; C_Y=""; C_R=""; C_D=""; C_0=""
C_H=""; C_S=""; C_TH=""; C_Z=""; C_Q=""; C_EL=""
if [[ -t 1 ]]; then
    C_B=$'\e[1m'; C_G=$'\e[32m'; C_Y=$'\e[33m'; C_R=$'\e[31m'; C_D=$'\e[2m'; C_0=$'\e[0m'
    C_H=$'\e[1;37;44m'      # step: white on blue, across the whole width
    C_TH=$'\e[1;4m'         # table header: bold, underlined
    C_Q=$'\e[1;36m'         # questions
    C_EL=$'\e[K'            # fill the line in the current background colour
    # Stripes need 256 colours; without an answer from the terminal dark applies
    # (Unraid's web terminal, most SSH terminals)
    STRIPES="${UB_STRIPES:-auto}"
    if [[ "$STRIPES" == "auto" ]]; then
        STRIPES="off"
        if [[ "${TERM:-}" == *256color* || "${COLORTERM:-}" == truecolor || "${COLORTERM:-}" == 24bit ]] && [[ -r /dev/tty ]]; then
            STRIPES="$(term_bg)"; STRIPES="${STRIPES:-dark}"
        fi
    fi
    case "$STRIPES" in
        dark)  C_Z=$'\e[48;5;236m'; C_S=$'\e[1;48;5;238m' ;;
        light) C_Z=$'\e[48;5;255m'; C_S=$'\e[1;48;5;253m' ;;
    esac
fi
say()  { printf '%s\n' "$*"; printf '%s\n' "$*" | sed 's/\x1b\[[0-9;]*[mK]//g' >>"$LOG_FILE"; }
# say2 <screen> <log> - where the two should look different
say2() { printf '%s\n' "$1"; printf '%s\n' "$2" >>"$LOG_FILE"; }
ok()   { say "  ${C_G}OK${C_0}      $*"; msg ok "$*"; }
hint() { say "  ${C_D}..${C_0}      $*"; msg hint "$*"; }
# hint_code <code> <params as JSON> <text>: a hint the office says in its own words (setup.msg.<code>, the params filled
# in; 2.34) - the terminal and the log get the English text
hint_code() { say "  ${C_D}..${C_0}      $3"; msg hint "$3" "$1" "$2"; }
wrn()  { WARNINGS=$((WARNINGS+1)); say "  ${C_Y}WARNING${C_0} $*"; msg warn "$*"; }
wrn_code() { WARNINGS=$((WARNINGS+1)); say "  ${C_Y}WARNING${C_0} $3"; msg warn "$3" "$1" "$2"; }
# hint_as / wrn_as <code> <text> [<key> <value>]...: the same with the params as pairs of strings (2.39: every hint and
# warning the office can show has a code). The code `more` continues the message before it (a second line of it): the
# office leaves it out where it says that message in its own words
hint_as() { local c="$1" t="$2"; shift 2; say "  ${C_D}..${C_0}      $t"; msg_as hint "$c" "$t" "$@"; }
wrn_as()  { local c="$1" t="$2"; shift 2; WARNINGS=$((WARNINGS+1)); say "  ${C_Y}WARNING${C_0} $t"; msg_as warn "$c" "$t" "$@"; }
msg_as() {
    [[ "$MODE" == "plan" || "$MODE" == "apply" || "$MODE" == "forget" ]] || return 0
    local l="$1" c="$2" t="$3" f='{}'; shift 3
    local -a a=()
    while (( $# >= 2 )); do a+=( --arg "$1" "$2" ); f+=" | .$1 = \$$1"; shift 2; done
    msg "$l" "$t" "$c" "$(jq -nc "${a[@]}" "$f" 2>/dev/null || printf '{}')"
}
bad()  { ERRORS=$((ERRORS+1));     say "  ${C_R}ERROR${C_0}   $*"; msg error "$*"; }
# ok_as / bad_as <code> <text> [<key> <value>]...: an OK or an error line the office says in its own words
# (setup.msg.<code>, 2.61: every one a plan, an apply or a forget records) - the terminal and the log get the English text
ok_as()  { local c="$1" t="$2"; shift 2; say "  ${C_G}OK${C_0}      $t"; msg_as ok "$c" "$t" "$@"; }
bad_as() { local c="$1" t="$2"; shift 2; ERRORS=$((ERRORS+1)); say "  ${C_R}ERROR${C_0}   $t"; msg_as error "$c" "$t" "$@"; }
# ub_msg_as <level> <code> <text> [<key> <value>]...: the engine's own coded lines (lib/common.sh err_as, 2.81) recorded
# like the setup's - counted and printed there already
ub_msg_as() { msg_as "$@"; }
# --check and the orphans' modes record no messages (msg): their plain ok/bad lines stay text - the orphans' result
# travels as kopia-orphans.json's code
# Collect messages for --plan/--apply: "level<US>step<US>text<US>code<US>params" (without colours; code and params - a
# JSON object on one line - for messages the office translates: every hint and warning since 2.39)
declare -a MSGS=()
STEP_ID=""
msg() {
    [[ "$MODE" == "plan" || "$MODE" == "apply" || "$MODE" == "forget" ]] || return 0
    local t
    t="$(sed 's/\x1b\[[0-9;]*[mK]//g' <<<"$2")"
    MSGS+=( "$1"$'\x1f'"$STEP_ID"$'\x1f'"$t"$'\x1f'"${3:-}"$'\x1f'"${4:-}" )
}
# The messages as JSON: {level, step, text} and, for the coded ones, {code, params}
msgs_json() {
    printf '%s\n' "${MSGS[@]}" | us_json level step text code params \
        | jq -c 'map(if (.code // "") == "" then del(.code, .params) else .params = ((.params | fromjson?) // {}) end)'
}
# explain <<'TXT' ... TXT  - background for a step (UB_EXPLAIN=0 switches it off)
explain() {
    local l
    if [[ "$EXPLAIN" == "0" || "$MODE" == "check" ]]; then cat >/dev/null; return 0; fi
    while IFS= read -r l; do say "  ${C_D}|${C_0} $l"; done
    say ""
}
STEP=0; STEPS=10
# A step as a coloured bar, a subsection as a slightly shaded line;
# the log keeps "== ... ==" and "-- ... --"
band() { # band <title> <log line>
    if [[ -n "$C_H" ]]; then say2 "${C_H}${C_EL} $1${C_0}"$'\n' "$2"; else say "$2"; fi
}
hdr() { STEP=$((STEP+1)); say ""; band "Step $STEP/$STEPS   $*" "== Step $STEP/$STEPS: $* =="; }
sub() {
    say ""
    if [[ -n "$C_S" ]]; then say2 "${C_S}${C_EL} $*${C_0}" "-- $* --"
    else say "${C_B}-- $* --${C_0}"; fi
}
# Tables: header underlined, every second row slightly shaded (on the
# screen only). Colour changes inside the row set the background again.
TROW=0
thead() { local h="$*" ind; ind="${h%%[! ]*}"; TROW=0; say "$ind${C_TH}${h#"$ind"}${C_0}"; }
trow() {
    local l="$*"
    TROW=$((TROW+1))
    if [[ -n "$C_Z" ]] && (( TROW % 2 == 0 )); then say "${C_Z}${C_EL}${l//"$C_0"/"$C_0$C_Z"}${C_0}"
    else say "$l"; fi
}

# Is there really someone to ask? (not with --yes and not in check mode)
interactive() { [[ "$YES" != "1" && "$MODE" != "check" ]]; }

REPLY=""
ask() { # ask <question> [default] -> REPLY
    local q="$1" d="${2-}"
    if [[ "$YES" == "1" || "$MODE" == "check" ]]; then REPLY="$d"; return 0; fi
    printf '%s%s%s%s: ' "$C_Q" "$q" "$C_0" "${d:+ [$d]}" >/dev/tty
    IFS= read -r REPLY </dev/tty || REPLY=""
    [[ -z "$REPLY" ]] && REPLY="$d"
    printf '%s > %s\n' "$q" "$REPLY" >>"$LOG_FILE"
    return 0
}
ask_yn() { # ask_yn <question> <y|n>  -> 0 = yes ("j" for ja counts too)
    ask "$1 (y/n)" "$2"
    [[ "${REPLY,,}" == j* || "${REPLY,,}" == y* ]]
}

##############################################################################
# Proposals (P) - the same keys as in settings.ini
##############################################################################
declare -A P=()
declare -A WHY=()          # reason per share
declare -A WHY_CODE=() WHY_ARG=()   # the same as code + value (for user interfaces)
why() { WHY[$1]="$4"; WHY_CODE[$1]="$2"; WHY_ARG[$1]="$3"; }   # why <share> <code> <value> <text>

declare -A OLD=()          # settings.ini as it was at the start
declare -a OLD_SECTIONS=()
old_keep()  { local k; OLD=(); for k in "${!CFG[@]}"; do OLD[$k]="${CFG[$k]}"; done; OLD_SECTIONS=( "${CFG_SECTIONS[@]}" ); }
old()       { local k="$1"; if [[ -n "${OLD[$k]:-}" ]]; then printf '%s' "${OLD[$k]##*$'\n'}"; else printf '%s' "${2-}"; fi; }
old_list()  { local k="$1" v; [[ -n "${OLD[$k]:-}" ]] || return 0; while IFS= read -r v; do [[ -n "$v" ]] && printf '%s\n' "$v"; done <<<"${OLD[$k]}"; }
old_names() { local s; for s in "${OLD_SECTIONS[@]}"; do [[ "$s" == "$1|"* ]] && printf '%s\n' "${s#*|}"; done; return 0; }
old_has()   { local s; for s in "${OLD_SECTIONS[@]}"; do [[ "$s" == "$1" ]] && return 0; done; return 1; }

pget() { local k="$1"; if [[ -n "${P[$k]+x}" ]]; then printf '%s' "${P[$k]}"; else printf '%s' "${2-}"; fi; }
pset() { P[$1]="$2"; }
plist() { local k="$1" v; [[ -n "${P[$k]:-}" ]] || return 0; while IFS= read -r v; do [[ -n "$v" ]] && printf '%s\n' "$v"; done <<<"${P[$k]}"; }
plist_add() { local k="$1" v="$2"; grep -Fxq -- "$v" <<<"$(plist "$k")" && return 0; if [[ -n "${P[$k]:-}" ]]; then P[$k]+=$'\n'"$v"; else P[$k]="$v"; fi; }
plist_del() { local k="$1" v="$2"; P[$k]="$(plist "$k" | grep -Fxv -- "$v")"; }
# Default: the existing settings.ini, otherwise a heuristic
pinit() { local k="$1" d="$2"; if [[ -n "${OLD[$k]+x}" ]]; then P[$k]="${OLD[$k]}"; else P[$k]="$d"; fi; }

##############################################################################
# Helpers
##############################################################################
# Physical script path -> /mnt/user/<share>/... (stays valid when the share moves)
ub_user_path() {
    local p="$UB_DIR" b
    for b in "${INV_BASES[@]}"; do
        if [[ "$p" == "${INV_BASE_PATH[$b]}/"* ]]; then printf '%s' "$UB_MNT/user/${p#"${INV_BASE_PATH[$b]}"/}"; return; fi
    done
    printf '%s' "$p"
}

# host path -> "share|relative" (relative without a leading /), "*|" for whole roots
path_share() {
    local p="${1%/}" b r
    [[ "$p" == "$UB_MNT" || "$p" == "$UB_MNT/user" || "$p" == "$UB_MNT/user0" ]] && { echo "*|"; return; }
    if [[ "$p" == "$UB_MNT/user/"* || "$p" == "$UB_MNT/user0/"* ]]; then r="${p#"$UB_MNT"/user/}"; r="${r#"$UB_MNT"/user0/}"
    else
        for b in "${INV_BASES[@]}"; do
            [[ "$p" == "${INV_BASE_PATH[$b]}" ]] && { echo "*|"; return; }
            [[ "$p" == "${INV_BASE_PATH[$b]}/"* ]] && { r="${p#"${INV_BASE_PATH[$b]}"/}"; break; }
        done
    fi
    [[ -z "${r:-}" ]] && return 1
    if [[ "$r" == */* ]]; then echo "${r%%/*}|${r#*/}"; else echo "$r|"; fi
}

# Is <relative> in the share caught by a simple, anchored ignore rule?
ignored_rel() { # ignored_rel <share> <relative>
    local s="$1" rel="$2" r
    [[ -z "$rel" ]] && return 1
    while IFS= read -r r; do
        [[ "$r" == /* ]] || continue
        r="${r#/}"; r="${r%/}"
        [[ -z "$r" || "$r" == *[\*\?\[]* ]] && continue
        [[ "$rel" == "$r" || "$rel" == "$r/"* ]] && return 0
    done <<<"$(plist "share|$s|kopia_ignore")"
    return 1
}

gb_fmt() { local g="$1"; [[ -z "$g" ]] && { printf '?'; return; }; [[ "$g" == "-1" ]] && { printf '>time'; return; }
           if (( g >= 1024 )); then printf '%d.%d TB' $((g/1024)) $(( (g%1024)*10/1024 )); else printf '%d GB' "$g"; fi; }

# Number list "1 3 5-7" -> numbers
expand_nums() { local t a b; local -a toks; read -r -a toks <<<"$*"; for t in "${toks[@]}"; do if [[ "$t" =~ ^([0-9]+)-([0-9]+)$ ]]; then a=${BASH_REMATCH[1]}; b=${BASH_REMATCH[2]}; seq "$a" "$b"; elif [[ "$t" =~ ^[0-9]{1,18}$ ]]; then num_of "$t"; echo; fi; done; }

##############################################################################
# Step 1: environment
##############################################################################
step_environment() {
    hdr "Environment"
    explain <<'TXT'
What happens here: setup.sh checks that everything the nightly run needs is there.
- zfs / btrfs: they make the snapshots. A snapshot freezes the state of a
  dataset or a disk within seconds; Kopia then reads calmly from this
  frozen state while the services are long running again.
- overlayfs: joins the snapshot parts of a share that lies on several bases
  (e.g. cache pool + array) into ONE view - the way /mnt/user does it live.
- jq: reads the JSON output of docker and kopia.
- notify: Unraid's notifications (bell, mail, push - depending on your Unraid settings).
- The schedule: the office's plugin starts backup.sh from its cron file (a copy
  outside the plugin folder needs a User Scripts entry, a 3-line call on the
  flash); settings, dumps and logs stay in the office's folders.
TXT
    say "  Script folder: $UB_DIR"
    say "  Data folder:   $UB_DATA"
    if [[ "$UB_DIR" == "$UB_BOOT"* ]]; then
        wrn_as flash_script_dir "The script folder is on the flash ($UB_BOOT) - better under $UB_MNT/user/appdata"
    fi
    local t miss=0
    for t in jq flock timeout gzip numfmt mountpoint awk du; do
        command -v "$t" >/dev/null 2>&1 || { bad_as tool_missing "Tool '$t' is missing" tool "$t"; miss=1; }
    done
    (( miss )) && { say "Without these tools it cannot go on."; exit 1; }
    if [[ -f /etc/unraid-version ]]; then t="$(sed -n 's/version="\(.*\)"/\1/p' /etc/unraid-version)"; ok_as unraid_version "Unraid $t" version "$t"
    else wrn_as no_unraid_version "/etc/unraid-version is missing - is this an Unraid server?"; fi
    # 2.54: Docker switched off (or not there) is a server of shares and VMs - no apps, nothing offsite (Kopia runs in a
    # container); Docker switched on but silent stays an error: its apps would be left out without a word
    if ub_docker_service_off; then
        hint_as docker_off "Docker is switched off (Settings > Docker) - no apps to back up; shares, VMs and the flash as usual, offsite (Kopia) needs Docker"
    elif ub_docker_answers; then          # 2.66 (B15): with a time limit (UB_DOCKER_ANSWER, 20 s) - a hung Docker never holds the look
        t="$(docker version -f '{{.Server.Version}}' 2>/dev/null)"; ok_as docker_version "Docker $t" version "$t"
    else
        t="Docker is switched on but does not answer - restart it (Settings > Docker) and look again"
        ERRORS=$((ERRORS+1)); say "  ${C_R}ERROR${C_0}   $t"; msg error "$t" docker_silent '{}'; exit 1
    fi
    mountpoint -q "$UB_MNT/user" && ok_as user_mounted "$UB_MNT/user is mounted" path "$UB_MNT/user" \
                                 || { bad_as user_missing "$UB_MNT/user is missing - start the array/pools first" path "$UB_MNT/user"; exit 1; }
    command -v zfs   >/dev/null 2>&1 && ok_as fs_present "zfs present" fs zfs     || hint_as fs_missing "zfs not present" fs zfs
    command -v btrfs >/dev/null 2>&1 && ok_as fs_present "btrfs present" fs btrfs || hint_as fs_missing "btrfs not present" fs btrfs
    grep -qw overlay /proc/filesystems 2>/dev/null || modprobe overlay 2>/dev/null
    grep -qw overlay /proc/filesystems 2>/dev/null && ok_as overlayfs "overlayfs present (shares across several bases)" \
        || wrn_as no_overlayfs "overlayfs is missing - shares across several bases appear as one subfolder per base"
    [[ -x "$UB_NOTIFY_BIN" ]] && ok_as notify "Unraid notifications available" || wrn_as no_notify "Unraid's notify is missing - no notifications"
    if ub_is_plugin; then
        ok_as plugin_schedule "The office's plugin schedules the nightly run (no User Scripts needed)"
    else
        [[ -d "$UB_BOOT/config/plugins/user.scripts" ]] && ok_as user_scripts "User Scripts installed" \
            || wrn_as no_user_scripts "Plugin 'User Scripts' not found - needed for the nightly run"
    fi
    user_scripts_other
}

##############################################################################
# Step 2: the basis (existing settings.ini)
##############################################################################
HAVE_SETTINGS="no"
ORIG_DUMPS_SHARE=""
step_basis() {
    hdr "Existing settings"
    explain <<'TXT'
If there already is a settings.ini, its values are the defaults - only what changed
since then is proposed anew. Otherwise the proposals come from the system itself.
You confirm or change; nothing is written until the end.
TXT
    if load_settings; then
        HAVE_SETTINGS="yes"
        ok_as settings_read "settings.ini read - the decisions so far are the defaults"
        local e; for e in "${CFG_ERRORS[@]}"; do wrn_as settings_error "settings.ini: $e" error "$e"; done
        # a key of one value given twice (cfg_load): the last one counts, Apply writes it once - said, never a list
        local tk tl tv
        for e in "${CFG_TWICE[@]}"; do
            IFS=$'\x1f' read -r tk tl tv <<<"$e"
            if [[ "$tv" == "$(cfg "$tk")" ]]; then
                hint_as settings_key_twice "settings.ini: '${tk##*|}' is in $(sec_display "${tk%|*}") twice (again in line $tl) - read once, Apply writes it once" \
                    key "${tk##*|}" section "$(sec_display "${tk%|*}")" line "$tl" value "$(cfg "$tk")"
            else
                wrn_as settings_key_differ "settings.ini: '${tk##*|}' is in $(sec_display "${tk%|*}") twice - the last one counts ('$(cfg "$tk")', line $tl), '$tv' before it is dropped at Apply" \
                    key "${tk##*|}" section "$(sec_display "${tk%|*}")" line "$tl" value "$(cfg "$tk")" dropped "$tv"
            fi
        done
    else
        CFG=(); CFG_SECTIONS=(); CFG_ERRORS=()
        # the partner offices --forget kept (2.27): only their [partner] sections
        if [[ -f "$UB_STATE/partners-kept.ini" && ! -L "$UB_STATE/partners-kept.ini" ]] && cfg_load "$UB_STATE/partners-kept.ini"; then
            local pk
            for pk in "${!CFG[@]}"; do [[ "$pk" == partner\|* ]] || unset 'CFG[$pk]'; done
            local -a psecs=(); for pk in "${CFG_SECTIONS[@]}"; do [[ "$pk" == partner\|* ]] && psecs+=( "$pk" ); done
            CFG_SECTIONS=( "${psecs[@]}" ); CFG_ERRORS=()
        fi
        apply_settings
        hint_as no_settings "No settings.ini yet - the proposals come from the system"
    fi
    old_keep
    ORIG_DUMPS_SHARE="$(old "general|dumps_share")"       # before --apply lays the decisions over it
    ORIG_ASLEEP_SET="${CFG[general|asleep_pools]:+yes}"  # settings.ini names asleep_pools (2.28): it is written again, wake too
    ORIG_PRESET_SET="${CFG[general|preset_new]:+yes}"    # settings.ini names preset_new (2.31): it is written again, auto too
    [[ "$MODE" == "apply" ]] && decisions_load

    # General defaults
    pinit "general|server"         "$(hostname -s 2>/dev/null)"
    pinit "general|mount_root"     "$UB_MNT/addons/$UB_OFFICE_SHARE/snapshots"
    pinit "general|view_root"      "$UB_MNT/addons/$UB_OFFICE_SHARE/btrfs-snap"
    # Before 2.14 both were folders directly in /mnt - move them to /mnt/addons (Kopia's
    # mapping has to follow for mount_root: step_kopia keeps the old one until it does)
    [[ "$(pget "general|mount_root")" == "$UB_MNT/backup-snapshots" ]] && pset "general|mount_root" "$UB_MNT/addons/$UB_OFFICE_SHARE/snapshots"
    [[ "$(pget "general|view_root")" == "$UB_MNT/btrfs-snap" ]] && pset "general|view_root" "$UB_MNT/addons/$UB_OFFICE_SHARE/btrfs-snap"
    pinit "general|btrfs_snap_dir" ".btrfs-snap"
    pinit "general|dumps_share"    ""             # the choice so far stays (before 2.14 it was guessed anew)
    pinit "general|keep_logs"      "60"
    pinit "general|min_free_gb"    "8"
    pinit "general|keep_mounts"    "no"
    pinit "general|notify_success" "yes"
    pinit "general|asleep_pools"   "wake"           # 2.28: wake = as before; skip = sleeping pools are left out that night
    [[ "$(pget "general|asleep_pools")" == "skip" ]] || pset "general|asleep_pools" "wake"
    # 2.31: the office's default for new things - auto = my proposals (new things wait for a decision), local, kopia.
    # Only the office applies it to what is new; here it is kept and carried in the plan, never acted on
    pinit "general|preset_new"     "auto"
    case "$(pget "general|preset_new")" in
        auto|local|kopia|partner|kopia_partner) ;;       # 2.42: partner = local + partner, kopia_partner = local + partner + offsite
        *) wrn_as preset_new_bad "preset_new = '$(pget "general|preset_new")' is not auto, local, kopia, partner or kopia_partner - taken as auto" value "$(pget "general|preset_new")"; pset "general|preset_new" "auto" ;;
    esac
    pinit "zfs|retention"          "7 4 6"
    pinit "btrfs|keep_days"        "7"
    pinit "btrfs|min_free_gb"      "150"
    pinit "btrfs|snapshot_all"     "no"
    pinit "drift|remind_days"      "7"
    pinit "drift|ignore"           ""
    pinit "docker|stop"            "all"
    pinit "docker|stop_timeout"    "60"
    pinit "kopia|keep_latest"      "7"
    pinit "kopia|keep_hourly"      "0"
    pinit "kopia|keep_daily"       "7"
    pinit "kopia|keep_weekly"      "4"
    pinit "kopia|keep_monthly"     "12"
    pinit "kopia|keep_annual"      "3"
    pinit "kopia|compression"      "inherit"
    pinit "kopia|ignore"           "$(printf '%s\n' .DS_Store '._*' '.Trash-*' '.Recycle.Bin/' '*@eaDir*' '*@__thumb*' '*SynoResource*')"
    # Ms. Dustdevil's storeroom never goes offsite: what lies there was backed up under its old
    # path before, and the local snapshots keep it until it is emptied (folders and datasets).
    # (2.36) A hidden folder now (.UnraidSecretaryOffice-trash); its old name stays left out too
    if ! grep -Fxq "$UB_STOREROOM_OLD*/" <<<"$(plist "kopia|ignore")"; then
        plist_add "kopia|ignore" "$UB_STOREROOM_OLD*/"
        hint_as storeroom_ignored "Kopia leaves out Ms. Dustdevil's storeroom ($UB_STOREROOM_OLD) - the local snapshots keep it" folder "$UB_STOREROOM_OLD"
    fi
    if ! grep -Fxq "$UB_STOREROOM*/" <<<"$(plist "kopia|ignore")"; then
        plist_add "kopia|ignore" "$UB_STOREROOM*/"
        hint_as storeroom_ignored "Kopia leaves out Ms. Dustdevil's storeroom under its new, hidden name ($UB_STOREROOM) - the local snapshots keep it" folder "$UB_STOREROOM"
    fi

    # Snapshot prefix: a prefix of its own, "uso-backup-". backup.sh never touches
    # snapshots of other tools (other prefixes) - not even when cleaning up.
    pinit "general|snap_prefix" "$UB_SNAP_PREFIX"
    # The old default (2.9-2.19) counts as the default: proposed as the new one, a normal change Apply
    # writes. backup.sh already names new snapshots so; the old ones age out by the retention (lib/common.sh 10)
    if [[ "$(pget "general|snap_prefix")" == "$UB_SNAP_PREFIX_LEGACY" ]]; then
        pset "general|snap_prefix" "$UB_SNAP_PREFIX"
        hint_as snap_prefix_new "Snapshot prefix: $UB_SNAP_PREFIX instead of the old default $UB_SNAP_PREFIX_LEGACY - the ${UB_SNAP_PREFIX_LEGACY}... snapshots stay the engine's and age out by the retention" \
            prefix "$UB_SNAP_PREFIX" old "$UB_SNAP_PREFIX_LEGACY"
    fi
    if command -v zfs >/dev/null 2>&1 && [[ -z "${OLD[general|snap_prefix]+x}" ]]; then
        local others
        others="$(zfs list -H -t snapshot -o name 2>/dev/null | snap_filter_not | sed -n 's/.*@\([a-zA-Z0-9_]*[-_]\).*/\1/p' \
                  | sort -u | head -5 | paste -sd' ' -)"
        [[ -n "$others" ]] && hint_as foreign_snapshots "ZFS snapshots of other tools present (prefix $others) - they stay untouched" prefixes "$others"
    fi
    pinit "kopia|container" ""
    pinit "kopia|identity"  ""
    pinit "flash|mode"      ""
    [[ -z "$(pget "flash|mode")" ]] && unset "P[flash|mode]"
    # apps and VMs with a Kopia source of their own (since 2.19): as they are - the office decides about them
    local k
    for k in "${!OLD[@]}"; do
        [[ "$k" == app\|* || "$k" =~ ^vm\|.+\|(kopia|folder|kopia_retention|kopia_ignore)$ ]] && P[$k]="${OLD[$k]}"
    done

    # From here on the proposals apply to inventory and plan
    _apply_P
    inv_scan; parts_zfs_whole
    docker_load
    vm_load
    setup_targets                        # 2.93: what a part is missing of is asked for every target (copies_any)
    parts_look_old                       # 2.87: what is missing keeps its entry, where it lay and its folders
    down_load
    apps_gone_drop
    # Kopia's container named in settings.ini but not there (removed; its template stays): kept as stored - the user
    # re-creates it from its template under the same name; said in the Kopia step (kopia_container_gone). Up to 2.65 the
    # proposal was cleared and Apply on the unchanged page dropped it (and its place in docker|known). Another Kopia
    # container there instead: that one is proposed, a change the Apply list shows. Docker off or silent: nobody knows.
    KOPIA_GONE=""
    if [[ -z "$(pget "kopia|container")" ]] || ! in_list "$(pget "kopia|container")" "${CT_NAMES[@]}"; then
        local kfound; kfound="$(kopia_find_container)"
        if [[ -n "$(pget "kopia|container")" && ( -z "$kfound" || "$DOCKER_SERVICE" != "yes" ) ]]; then
            KOPIA_GONE="$(pget "kopia|container")"
        else
            pset "kopia|container" "$kfound"
        fi
        _apply_P
    fi
}

# [app "<name>"] sections whose app is gone (2.40): no container of that name and none of that Compose project any
# more - the section is dropped from the proposals (Apply leaves it out of settings.ini, like a gone share's entry;
# with --apply also when the decisions still name it) and said once; the plan lists it (apps[] gone). Docker not
# answering: nobody knows - kept as it is.
declare -a APPS_GONE=()
apps_gone_drop() {
    APPS_GONE=()
    ub_docker_answers || return 0
    local -A have=()
    local c n k
    for c in "${CT_NAMES[@]}"; do have[$c]=1; have[${CT_PROJECT[$c]:-$c}]=1; done
    while IFS= read -r n; do
        [[ -z "$n" || -n "${have[$n]:-}" ]] && continue
        # 2.60: a Compose stack brought down (no container) whose project is still there is stopped, not gone
        if [[ -n "${DOWN_PROJ[$n]:-}" || -n "${DOWN_PROJ[${n,,}]:-}" ]]; then down_say "${DOWN_PROJ[$n]:-${DOWN_PROJ[${n,,}]}}"; continue; fi
        APPS_GONE+=( "$n" )
        for k in "${!P[@]}"; do
            if [[ "$k" == "app|$n|"* ]]; then unset 'P[$k]'; fi
        done
        hint_as app_gone "App '$n' is in settings.ini, it no longer exists (no container, no Compose project) - its entry is removed" name "$n"
    done <<<"$(old_names app)"
    (( ${#APPS_GONE[@]} )) && _apply_P
    return 0
}

# Compose stacks brought down (2.60): a stack of the Compose Manager with a compose file but not one container (docker
# compose down removes them) is stopped, not gone - its [app] section, its dumps, its Nextclouds and its containers in
# [docker] no_stop / skip / known stay exactly as stored, said once per stack (hint stopped_kept). Only a stack whose
# project is gone too (no container AND no compose project) is gone. Docker not answering: nothing is known (as before).
declare -A DOWN_PROJ=()      # project id (as Docker would label its containers) -> the stack's name
declare -a DOWN_SVC=()       # "stack<US>service<US>container_name<US>ids (<RS>)" of the stacks brought down
declare -A DOWN_SAID=()
down_load() {
    DOWN_PROJ=(); DOWN_SVC=(); DOWN_SAID=()
    [[ "$DOCKER_SERVICE" == "yes" ]] && ub_docker_answers || return 0
    compose_scan
    local -A live=() down=() idsof=()
    local c r st ids id up svc cname
    for c in "${CT_NAMES[@]}"; do [[ -n "${CT_PROJECT[$c]}" ]] && live[${CT_PROJECT[$c],,}]=1; done
    for r in "${COMPOSE_PROJ[@]}"; do
        st="${r%%$'\x1f'*}"; ids="${r#*$'\x1f'}"; up=0
        while IFS= read -r id; do [[ -n "$id" && -n "${live[${id,,}]:-}" ]] && up=1; done <<<"${ids//$'\x1e'/$'\n'}"
        (( up )) && continue
        down[$st]=1; idsof[$st]="$ids"
        while IFS= read -r id; do [[ -n "$id" ]] && DOWN_PROJ[$id]="$st"; done <<<"${ids//$'\x1e'/$'\n'}"
    done
    for r in "${COMPOSE_SVC[@]}"; do
        IFS=$'\x1f' read -r st svc cname <<<"$r"
        [[ -n "${down[$st]:-}" ]] && DOWN_SVC+=( "$st"$'\x1f'"$svc"$'\x1f'"$cname"$'\x1f'"${idsof[$st]}" )
    done
    return 0
}
# down_ct <container> -> the stack brought down it belongs to (its service's container_name, or the name compose gives
# it: <project>-<service>-<n> / <project>_<service>_<n>); 1 = none
down_ct() {
    local n="$1" r st svc cname ids id sep tail
    [[ -n "$n" ]] || return 1
    for r in "${DOWN_SVC[@]}"; do
        IFS=$'\x1f' read -r st svc cname ids <<<"$r"
        if [[ -n "$cname" ]]; then [[ "$n" == "$cname" ]] && { printf '%s' "$st"; return 0; }; continue; fi
        while IFS= read -r id; do
            [[ -z "$id" ]] && continue
            for sep in - _; do
                [[ "$n" == "$id$sep$svc$sep"* ]] || continue
                tail="${n#"$id$sep$svc$sep"}"
                is_uint "$tail" && { printf '%s' "$st"; return 0; }
            done
        done <<<"${ids//$'\x1e'/$'\n'}"
    done
    return 1
}
down_say() { # once per stack
    [[ -n "$1" && -z "${DOWN_SAID[$1]:-}" ]] || return 0
    DOWN_SAID[$1]=1
    hint_as stopped_kept "$1: not running right now - checked when it runs; its settings stay as they are" name "$1"
}
# down_keep_list <key>: the stored entries of a [docker] list whose container belongs to a stack brought down -> DOWN_KEPT
declare -a DOWN_KEPT=()
down_keep_list() {
    local n st
    DOWN_KEPT=()
    while IFS= read -r n; do
        [[ -n "$n" ]] || continue
        in_list "$n" "${CT_NAMES[@]}" && continue
        st="$(down_ct "$n")" || continue
        DOWN_KEPT+=( "$n" ); down_say "$st"
    done <<<"$(old_list "$1")"
    return 0
}

# P -> CFG -> variables (so that inventory/plan/Kopia work with the proposals)
_apply_P() {
    local k
    CFG=(); CFG_SECTIONS=()
    local -A seen=()
    for k in "${!P[@]}"; do
        CFG[$k]="${P[$k]}"
        local sec="${k%|*}"
        [[ -z "${seen[$sec]:-}" ]] && { seen[$sec]=1; CFG_SECTIONS+=( "$sec" ); }
    done
    apply_settings
}

##############################################################################
# Step 3: offsite backup with Kopia - yes or no?
##############################################################################
step_offsite() {
    hdr "Offsite backup with Kopia?"
    explain <<'TXT'
Without Kopia everything stays on this server: local ZFS/btrfs snapshots and database
dumps. That helps against deleting by mistake and broken updates - not against fire,
theft, a power surge or the server failing completely.

What Kopia would do here:
- Every night, right after the snapshots, Kopia reads the frozen states under
  <mount_root>/<share> and uploads only what is new. Files are split into
  blocks and deduplicated (across shares too), compressed if you like.
- Everything is encrypted here on the server BEFORE uploading (AES-256-GCM or
  ChaCha20-Poly1305, key from the repository password). The storage provider sees
  only unreadable blocks - neither contents nor file names.
- The target is S3-compatible storage (e.g. Backblaze B2, Wasabi, MEGA S4, Hetzner,
  your own MinIO/Garage); Kopia can also do SFTP, WebDAV, B2, Azure, GCS or local.
- Kopia keeps versions according to the retention (e.g. 7 daily, 4 weekly,
  12 monthly, 3 yearly) and clears away the rest itself.

You set up the connection to the repository ONCE yourself in the KopiaUI (Repository >
S3: endpoint, bucket, access key, secret key, repository password). For security
reasons setup.sh deliberately does not ask for these: access keys and password should
never end up in scripts, logs or settings.ini - Kopia keeps them in its own
config inside the container.
IMPORTANT: Without the repository password the backup cannot be restored, not even by
the provider. Keep it separately (password manager and on paper).

What setup.sh checks and sets up afterwards: the Kopia container (e.g. imagegenius/kopia
from Community Apps, PUID=0/PGID=0), the mapping of <mount_root> (Read Only - Slave),
the connection, the policies per share and old sources.
Without Kopia now: it can be switched on any time later with another setup.sh run.
TXT
    local n has_ct="" dflt
    for n in "${CT_NAMES[@]}"; do is_kopia_image "${CT_IMAGE[$n]}" && has_ct="$n"; done
    if [[ -n "${OLD[kopia|enabled]+x}" ]]; then dflt="$([[ $(old "kopia|enabled") == yes ]] && echo y || echo n)"
    elif [[ -n "$has_ct" ]]; then dflt="y"
    else dflt="n"; fi
    if [[ "$DOCKER_SERVICE" == "no" ]]; then :        # 2.54: the environment step said Docker is off - Kopia needs it
    elif [[ -n "${KOPIA_GONE:-}" ]]; then :          # its own words in the Kopia step (kopia_container_gone)
    elif [[ -n "$has_ct" ]]; then hint_as kopia_container "Kopia container found: $has_ct" name "$has_ct"
    else hint_as kopia_container_none "No Kopia container found (image with 'kopia' in its name)"; fi
    if ask_yn "Set up offsite backup with Kopia?" "$dflt"; then
        pset "kopia|enabled" yes
        if [[ ! -d "$MOUNT_ROOT" ]]; then
            if mkdir -p "$MOUNT_ROOT"; then ok_as mount_root_created "$MOUNT_ROOT created (target for the Kopia mapping)" path "$MOUNT_ROOT"
            else bad_as mount_root_failed "$MOUNT_ROOT could not be created" path "$MOUNT_ROOT"; fi
        else
            ok_as mount_root_exists "$MOUNT_ROOT exists" path "$MOUNT_ROOT"
        fi
        hint_as mnt_in_ram "Unraid keeps /mnt in RAM: after a reboot Docker creates the folder again when the Kopia container starts."
    else
        pset "kopia|enabled" no
        ok_as kopia_without "Without Kopia: local snapshots and dumps. Shares can be 'snapshot' or 'off'."
    fi
    _apply_P
}

##############################################################################
# Step 4: shares
##############################################################################
declare -a SH=()     # order shown
declare -A SH_GB=() SH_BYTES=()

# The share Unraid's syslog server writes into (rsyslog.cfg: local_server on, server_folder /mnt/user/<share>):
# the routers' lines, not the user's - proposed not backed up (why code syslog). Prints the share's name.
syslog_share() {
    local f="${UB_RSYSLOG_CFG:-$UB_BOOT/config/rsyslog.cfg}" on folder
    [[ -f "$f" ]] || return 1
    on="$(sed -n 's/^local_server="\{0,1\}\([^"]*\)"\{0,1\}[[:space:]]*$/\1/p' "$f" | tail -n 1)"
    folder="$(sed -n 's/^server_folder="\{0,1\}\([^"]*\)"\{0,1\}[[:space:]]*$/\1/p' "$f" | tail -n 1)"
    [[ "$on" == "1" && "$folder" =~ ^/mnt/user/([^/]+)/?$ ]] || return 1
    printf '%s' "${BASH_REMATCH[1]}"
}

# Proposal for a share not yet in settings.ini -> PROP_MODE, WHY[s]
# (no $(...): the reason in WHY must arrive in this shell)
PROP_MODE=""
share_propose() {
    local s="$1" gb n img b src r
    if ! share_name_ok "$s"; then why "$s" name_bad "" "name with @ : \" or | is not supported"; PROP_MODE=off; return; fi
    case "$s" in
        system)  why "$s" system "" "Docker image/libvirt - created anew"; PROP_MODE=off; return ;;
        domains)
            # Since 2.16 every VM is held (freeze/pause/shutdown) for the seconds of the snapshot:
            # with snapshots the VM disks are consistent; without them (live) they are not
            if [[ "${INV_METHOD[$s]:-}" == "snap" ]]; then
                why "$s" domains_snap "" "VM disks - local snapshot, each VM held for it (see the VMs)"; PROP_MODE=snapshot
            else
                why "$s" domains "" "VM vdisks - running VMs are not consistent, VM backup separately"; PROP_MODE=off
            fi
            return ;;
    esac
    # Unraid's syslog server writes here: the routers' words, not yours
    local sl
    if sl="$(syslog_share)" && [[ "$s" == "$sl" ]]; then
        why "$s" syslog "" "Unraid's syslog server writes here - the router's words, not yours"; PROP_MODE=off; return
    fi
    # Time Machine target: already holds the backups of other computers and
    # keeps changing in large blocks
    local tm
    if tm="$(timemachine_reason "$s")"; then
        why "$s" timemachine "$tm" "Time Machine ($tm) - backups of other computers"; PROP_MODE=off; return
    fi
    if matches_any "$s" "${DRIFT_IGNORE[@]}"; then why "$s" drift_ignore "" "matches drift.ignore"; PROP_MODE=off; return; fi
    # Never back up the config, cache, logs or local repository of the Kopia container
    # (data mappings for Kopia sources of its own do not count)
    if [[ -n "$KOPIA_CONTAINER" ]]; then
        local dst
        while IFS='|' read -r src dst _; do
            [[ -z "$src" ]] && continue
            kopia_workdir "$dst" || continue
            r="$(path_share "$src")" || continue
            [[ "${r%%|*}" == "$s" && -z "${r#*|}" ]] && { why "$s" kopia_workdir "" "Kopia's config/cache/repository"; PROP_MODE=off; return; }
        done <<<"${CT_BINDS[$KOPIA_CONTAINER]:-}"
    fi
    gb="${SH_GB[$s]:-}"
    if [[ "$gb" == "-1" ]] || { [[ -n "$gb" ]] && (( gb > 500 )); }; then
        # Never switch container data (appdata & co.) off because of its size - there
        # the big folders (caches, blockchains ...) are left out, not the share
        if is_container_share "$s"; then
            why "$s" big_container "$gb" "container data, big ($(gb_fmt "$gb")) - leave out big folders right after"; PROP_MODE=kopia; return
        fi
        why "$s" big "$gb" "big ($(gb_fmt "$gb")) - decide on purpose"; PROP_MODE=off; return
    fi
    [[ "${INV_METHOD[$s]}" == "none" ]] && { why "$s" empty "" "still empty"; PROP_MODE=kopia; return; }
    # Size unknown (no ZFS, not measured): send nothing offsite without asking
    if [[ -z "$gb" ]] && ! is_container_share "$s"; then
        why "$s" size_unknown "" "size unknown - measure or decide on purpose"; PROP_MODE=snapshot; return
    fi
    why "$s" new "" "new"; PROP_MODE=kopia
}

share_table() {
    local i=0 s mode meth gb note
    say ""
    thead "$(printf '  %-3s %-24s %-20s %-8s %-9s %-9s %s' No Share Location Method Size Mode Note)"
    for s in "${SH[@]}"; do
        i=$((i+1))
        mode="$(pget "share|$s|mode")"
        meth="$(share_method "$s")"; [[ "$meth" == "snap" ]] && meth="${INV_LAYOUT[$s]:-}"
        gb="$(gb_fmt "${SH_GB[$s]:-}")"
        note="${WHY[$s]:-}"
        [[ "$mode" != "off" && -n "${INV_NOTE[$s]:-}" ]] && note="${note:+$note; }$(head -1 <<<"${INV_NOTE[$s]}")"
        case "$mode" in kopia) mode="${C_G}kopia${C_0}    " ;; snapshot) mode="${C_Y}snapshot${C_0} " ;; off) mode="${C_D}off${C_0}      " ;; esac
        trow "$(printf '  %-3s %-24s %-20s %-8s %-9s ' "$i" "${s:0:24}" "$(inv_locnames_short "$s" | cut -c1-20)" "$meth" "$gb")${mode} ${note}"
    done
}

share_details() { # editing one share in detail
    local s="$1" c x
    while :; do
        sub "Share '$s'"
        say "  Location:    $(inv_locnames "$s")  ($(share_method "$s"), ${INV_LAYOUT[$s]:-})"
        say "  Mode:        $(pget "share|$s|mode")"
        say "  Method:      $(pget "share|$s|method" auto)"
        say "  ZFS retention:      $(pget "share|$s|retention" "$(pget "zfs|retention")")  (newest weekly monthly)"
        say "  Kopia retention:    $(pget "share|$s|kopia_retention" "like all shares")  (latest hourly daily weekly monthly annual)"
        say "  Kopia ignores:"; plist "share|$s|kopia_ignore" | sed 's/^/                 /' | while IFS= read -r x; do say "$x"; done
        if [[ -n "${INV_CHILDREN[$s]:-}" ]]; then
            say "  Child datasets:"
            while IFS='|' read -r _ c _; do
                [[ -z "$c" ]] && continue
                if grep -Fxq -- "$c" <<<"$(plist "share|$s|exclude_dataset")"; then say "                 $c  (excluded)"
                else say "                 $c"; fi
            done <<<"${INV_CHILDREN[$s]}"
        fi
        [[ -n "${INV_NOTE[$s]:-}" ]] && printf '%s' "${INV_NOTE[$s]}" | while IFS= read -r x; do say "  Note:        $x"; done
        say "  [r] ZFS retention  [k] Kopia retention  [i] add ignore  [x] remove ignore"
        say "  [m] method auto/live  [e] child dataset out/in  [Enter] back"
        ask "  Choice" ""
        case "$REPLY" in
            r) ask "  Retention (d w m)" "$(pget "share|$s|retention" "$(pget "zfs|retention")")"
               [[ "$REPLY" =~ ^[0-9]+\ [0-9]+\ [0-9]+$ ]] && pset "share|$s|retention" "$REPLY" || say "  invalid" ;;
            k) ask "  Kopia: latest hourly daily weekly monthly annual (empty = like all shares)" "$(pget "share|$s|kopia_retention")"
               if [[ -z "$REPLY" ]]; then unset 'P[share|$s|kopia_retention]'
               elif [[ "$REPLY" =~ ^([0-9]+|inherit)(\ ([0-9]+|inherit)){5}$ ]]; then pset "share|$s|kopia_retention" "$REPLY"
               else say "  invalid - six numbers or inherit"; fi ;;
            i) ask "  Rule (e.g. /cache/ - relative to the share)" ""
               [[ -n "$REPLY" ]] && plist_add "share|$s|kopia_ignore" "$REPLY" ;;
            x) ask "  Which rule to remove" ""
               [[ -n "$REPLY" ]] && plist_del "share|$s|kopia_ignore" "$REPLY" ;;
            m) if [[ "$(pget "share|$s|method" auto)" == "auto" ]]; then pset "share|$s|method" live; else pset "share|$s|method" auto; fi ;;
            e) ask "  Dataset name" ""
               if [[ -n "$REPLY" ]]; then
                   if grep -Fxq -- "$REPLY" <<<"$(plist "share|$s|exclude_dataset")"; then plist_del "share|$s|exclude_dataset" "$REPLY"
                   else plist_add "share|$s|exclude_dataset" "$REPLY"; fi
               fi ;;
            "") return 0 ;;
        esac
        _apply_P
    done
}

# Is the share a Time Machine target? Prints the reason (returns 0 = yes).
#   - SMB export "Yes/Time Machine" in Unraid's share config
#   - a Time Machine container (e.g. mbentley/timemachine) maps it
#   - the name says so (timemachine, time_machine, time-machine)
timemachine_reason() {
    local s="$1" n src r
    if grep -qE '^shareExport="et' "$UB_SHARES_CFG/$s.cfg" 2>/dev/null; then echo "SMB export"; return 0; fi
    for n in "${CT_NAMES[@]}"; do
        [[ "${CT_IMAGE[$n],,}" == *timemachine* || "${CT_IMAGE[$n],,}" == *time-machine* ]] || continue
        while IFS='|' read -r src _ _; do
            [[ -z "$src" ]] && continue
            r="$(path_share "$src")" || continue
            [[ "${r%%|*}" == "$s" ]] && { echo "container $n"; return 0; }
        done <<<"${CT_BINDS[$n]:-}"
    done
    case "${s,,}" in *timemachine*|*time_machine*|*time-machine*|*"time machine"*) echo "name"; return 0 ;; esac
    return 1
}

# Does the share hold the data of several containers (appdata & co.)?
is_container_share() {
    [[ "$1" == "appdata" ]] && return 0
    (( $(appdata_suggestions "$1" | cut -d'|' -f2 | sort -u | wc -l) >= 3 ))
}

# Target path in the Kopia container that holds Kopia's own working data?
kopia_workdir() { [[ "$1" =~ ^/(config|cache|logs|tmp|backups|repo|repository|app/config|app/cache|app/logs)(/|$) ]]; }

# Folders of an "appdata-like" share that belong to containers
appdata_suggestions() { # appdata_suggestions <share>  -> lines "folder|container"
    local s="$1" n src dst r rel
    for n in "${CT_NAMES[@]}"; do
        while IFS='|' read -r src dst _; do
            [[ -z "$src" ]] && continue
            [[ "$n" == "$KOPIA_CONTAINER" ]] && ! kopia_workdir "$dst" && continue
            r="$(path_share "$src")" || continue
            [[ "${r%%|*}" == "$s" ]] || continue
            rel="${r#*|}"; [[ -z "$rel" ]] && continue
            printf '%s|%s\n' "${rel%%/*}" "$n"
        done <<<"${CT_BINDS[$n]:-}"
    done | sort -u
}

# 2.66 (scenario B18): a share whose config names a pool that isn't there (removed, renamed, not mounted) - Unraid writes
# nothing new into the share (ENOMEDIUM, «No medium found») while its files on the bases that are there stay readable and
# are planned as usual. Said per share with the pool (share_pool_missing). A share on the array only (shareUseCache no)
# keeps an old pool name harmlessly. Only the share configs on the flash are read, never a disk.
share_pool_check() {
    local s f use key p b
    local -A pools=()
    for b in "${INV_BASES[@]}"; do [[ "${INV_BASE_KIND[$b]:-}" == pool ]] && pools[$b]=1; done
    for s in "${SH[@]}"; do
        f="$UB_SHARES_CFG/$s.cfg"
        [[ -f "$f" && ! -L "$f" ]] || continue
        use="$(sed -n 's/^shareUseCache="\{0,1\}\([^"]*\)"\{0,1\}[[:space:]]*$/\1/p' "$f" 2>/dev/null | tail -n 1)"
        [[ "$use" == no ]] && continue
        for key in shareCachePool shareCachePool2; do
            p="$(sed -n "s/^$key=\"\{0,1\}\([^\"]*\)\"\{0,1\}[[:space:]]*\$/\1/p" "$f" 2>/dev/null | tail -n 1)"
            [[ -z "$p" || -n "${pools[$p]:-}" ]] && continue
            wrn_as share_pool_missing "Share '$s' is set to the pool '$p', which isn't there - Unraid writes nothing new into the share (No medium found). Choose a pool that is there in Shares > $s, or bring the pool back" share "$s" pool "$p"
        done
    done
    return 0
}

# kopia_copies (2.89, review B2) - something takes Kopia copies: «main» switched on, or a Kopia target of targets.ini that
# is whole or waits for its repository (a share in mode kopia stays local until it has one - backup.sh's copies_any()), or
# (2.92) a whole unencrypted USB disk: its units are the same.
# targets.ini is read once (targets_load: never fails, no file = no targets)
SETUP_TGT_READ=""
setup_targets() { [[ -n "$SETUP_TGT_READ" ]] || { targets_load; SETUP_TGT_READ=1; }; return 0; }
kopia_copies() {
    is_yes "$KOPIA_ENABLED" && return 0
    setup_targets
    (( ${TGT_KOPIA_N:-0} + ${TGT_FILES_N:-0} > 0 )) && return 0
    local id
    for id in "${TGT_IDS[@]}"; do
        [[ "${TGT_PROBLEM[$id]:-}" == "no_repo" && "${TGT[$id|mode]:-}" == "kopia" ]] && return 0
    done
    return 1
}

declare -A SH_OPEN=() VM_OPEN=()      # 2.99.12: new and not among --apply's decisions: no section is written, it stays new

step_shares() {
    hdr "Shares"
    explain <<'TXT'
A share is the unit you decide about. Per share:
  kopia     local snapshot + Kopia (offsite). Kopia source: <mount_root>/<share>
  snapshot  local snapshot only (quick to get back, no offsite)
  off       nothing at all
Method (derived from the file system):
  single    the share lies on one base -> the snapshot is mounted directly
  overlay   the share lies on several bases (pool + array, several disks) -> the snapshots
            are joined into one view with overlayfs; the pool comes first, as in /mnt/user
  split     like overlay, but with child datasets -> overlayfs shows no sub-mounts,
            so every base appears as a subfolder
  live      the base cannot do snapshots (e.g. XFS) -> /mnt/user/<share> is bound
            read-only; Kopia reads the live state (databases there are safe only through a dump)
Id: ZFS shares remember the dataset GUID, others the inode number of the folder.
If a share is renamed, backup.sh recognises it by that and reports the rename.
Size over 500 GB -> proposal "off", so that nothing big goes offsite without asking.
TXT
    local s mode gb
    SH=( "${INV_SHARES[@]}" )
    while IFS= read -r s; do [[ -n "$s" ]] && ! inv_has_share "$s" && SH+=( "$s" ); done < <(old_names share)
    share_pool_check

    # Sizes: ZFS at once, otherwise du (with a time limit)
    local measure="no"
    for s in "${INV_SHARES[@]}"; do [[ -z "${INV_GB[$s]}" && "${INV_METHOD[$s]}" != "none" ]] && measure="ask"; done
    if [[ "$measure" == "ask" && "$SIZE_TIMEOUT" != "0" ]]; then
        if ask_yn "Measure the size of shares without a ZFS dataset of their own? (du, at most ${SIZE_TIMEOUT}s per share, wakes array disks)" y; then
            measure="yes"
        fi
    fi
    for s in "${INV_SHARES[@]}"; do
        if [[ -n "${INV_GB[$s]}" ]]; then SH_GB[$s]="${INV_GB[$s]}"; SH_BYTES[$s]="${INV_BYTES[$s]:-}"
        elif [[ "$measure" == "yes" && "${INV_METHOD[$s]}" != "none" ]]; then
            interactive && printf '  measuring %-40s\r' "$s" >/dev/tty
            SH_BYTES[$s]="$(inv_measure "$s" "$SIZE_TIMEOUT")"
            if is_uint "${SH_BYTES[$s]}"; then SH_GB[$s]="$(to_gb "${SH_BYTES[$s]}")"; else SH_GB[$s]=-1; SH_BYTES[$s]=""; fi
        fi
    done
    interactive && printf '%-60s\r' "" >/dev/tty

    # Spotting renames: a vanished share with the same id
    local -A gone_by_id=()
    local id o k
    while IFS= read -r s; do
        [[ -z "$s" ]] && continue
        inv_has_share "$s" && [[ "${INV_METHOD[$s]}" != "none" ]] && continue
        id="$(old "share|$s|id")"; [[ -n "$id" && "$id" != *":?" ]] && gone_by_id[$id]="$s"
    done < <(old_names share)

    # Proposals
    for s in "${SH[@]}"; do
        o=""
        # A share without data (Unraid config only) has no id -> no matching
        if inv_has_share "$s" && ! old_has "share|$s" && [[ -n "${INV_ID[$s]:-}" ]]; then
            o="${gone_by_id[${INV_ID[$s]}]:-}"
        fi
        if [[ -n "$o" ]]; then
            for k in mode retention kopia_retention method kopia_ignore kopia_known exclude_dataset; do
                [[ -n "${OLD[share|$o|$k]+x}" ]] && P[share|$s|$k]="${OLD[share|$o|$k]}"
            done
            why "$s" renamed_from "$o" "renamed from '$o' - settings taken over"
            why "$o" renamed_to "$s" "no longer exists (renamed to '$s')"
        elif old_has "share|$s"; then
            [[ -z "${WHY[$s]:-}" ]] && why "$s" previous "" "as before"
            pinit "share|$s|mode" off
            # Kopia was just switched on: what ran only locally so far comes along
            if is_yes "$KOPIA_ENABLED" && [[ "$(old "kopia|enabled" yes)" == "no" && "$(pget "share|$s|mode")" == "snapshot" ]]; then
                pset "share|$s|mode" kopia; why "$s" kopia_on "" "Kopia newly switched on"
            fi
        elif [[ "$MODE" == "apply" ]] && inv_has_share "$s" && [[ "$s" != "$(pget "general|dumps_share")" ]]; then
            # 2.99.12: --apply writes decisions, no proposals: a share none came along for (left open in the office's dialog, or
            # made after the plan) stays new, like a container does - until now it was taken in as proposed, offsite too
            SH_OPEN[$s]=1; why "$s" open "" "new - nothing decided yet"
            pset "share|$s|mode" off
            hint_as share_open "Share '$s' is new and nothing was decided about it - it stays out of the backup until you do" share "$s"
        else
            share_propose "$s"
            pset "share|$s|mode" "$PROP_MODE"
        fi
        # Without Kopia there is only local or nothing (2.89: «main» off and no Kopia target - a USB disk alone takes them)
        if ! kopia_copies && [[ "$(pget "share|$s|mode")" == "kopia" ]]; then
            pset "share|$s|mode" snapshot; why "$s" kopia_off_local "" "${WHY[$s]:+${WHY[$s]}; }Kopia off -> local"
        fi
        # 2.55: no local snapshot where the file system has none (XFS or btrfs-less disks, a share over XFS and ZFS) -
        # a proposal of «local» there would back up nothing: «off» with the reason, Kopia (offsite) reads it live when
        # chosen. A choice made earlier stays and is warned about after the editing (share_no_snapshots)
        if [[ "${INV_METHOD[$s]:-}" == "live" && "$(pget "share|$s|mode")" == "snapshot" \
              && "${WHY_CODE[$s]:-}" != "previous" && "${WHY_CODE[$s]:-}" != "renamed_from" ]]; then
            pset "share|$s|mode" off
            why "$s" no_snapshots "" "lies on a file system without snapshots - no local snapshot; Kopia (offsite) reads it live, or leave it out"
        fi
        if ! inv_has_share "$s"; then
            [[ "${WHY[$s]:-}" == "no longer exists"* ]] || why "$s" gone "" "no longer exists - the entry is removed"
        fi
        [[ -n "${P[share|$s|retention]+x}" ]] || pinit "share|$s|retention" ""
        [[ -z "$(pget "share|$s|retention")" ]] && unset 'P[share|$s|retention]'
        [[ -n "${P[share|$s|kopia_retention]+x}" ]] || pinit "share|$s|kopia_retention" ""
        [[ -z "$(pget "share|$s|kopia_retention")" ]] && unset 'P[share|$s|kopia_retention]'
        [[ -n "${P[share|$s|method]+x}" ]]          || pinit "share|$s|method"          "auto"
        [[ -n "${P[share|$s|kopia_ignore]+x}" ]]    || pinit "share|$s|kopia_ignore"    ""
        [[ -n "${P[share|$s|exclude_dataset]+x}" ]] || pinit "share|$s|exclude_dataset" ""
        # the folders that go to Kopia (2.21): as recorded - share_known_all decides at the end
        [[ -z "${P[share|$s|kopia_known]+x}" && -n "${OLD[share|$s|kopia_known]+x}" ]] && P[share|$s|kopia_known]="${OLD[share|$s|kopia_known]}"
    done
    _apply_P

    parts_setup_say
    # 2.69: a share Unraid deleted whose dataset its snapshots keep - the runs leave it out (plan_build); the way said,
    # nothing of it changed or destroyed here
    for s in "${SH[@]}"; do
        share_deleted_left "$s" || continue
        wrn_as share_deleted_snapshots "Share '$s' was deleted in Unraid, but its dataset ($SDL_DS) stays: $SDL_SNAPS snapshot(s) keep it - the runs leave it out. To let it go: delete its snapshots (Ms. Snapshotini), then delete the share in Unraid again" \
            share "$s" datasets "$SDL_DS" snapshots "$SDL_SNAPS"
    done

    # Always ignore Kopia's own folders in appdata-like shares
    local dir n line
    for s in "${SH[@]}"; do
        [[ "$(pget "share|$s|mode")" == "kopia" ]] || continue
        while IFS='|' read -r dir n; do
            [[ -z "$dir" ]] && continue
            if [[ "$n" == "$KOPIA_CONTAINER" ]] && ! grep -Fxq "/$dir/" <<<"$(plist "share|$s|kopia_ignore")"; then
                plist_add "share|$s|kopia_ignore" "/$dir/"
                hint_as kopia_own_folder "Share '$s': /$dir/ belongs to the Kopia container - ignored" share "$s" folder "$dir"
            fi
        done < <(appdata_suggestions "$s")
    done
    # Editing
    while :; do
        share_table
        interactive || break
        say ""
        if kopia_copies; then
            say "  ${C_D}k <no..> = kopia   s <no..> = local snapshot only   o <no..> = off   d <no> = details/ignores${C_0}"
        else
            say "  ${C_D}s <no..> = local snapshot   o <no..> = off   d <no> = details   (Kopia is off)${C_0}"
        fi
        say "  ${C_D}Numbers also as a range, e.g. 'o 4 7-9'. Enter = take it like this${C_0}"
        ask "Shares" ""
        [[ -z "$REPLY" ]] && break
        local cmd rest i
        cmd="${REPLY%% *}"; rest="${REPLY#"$cmd"}"
        for i in $(expand_nums "$rest"); do
            s="${SH[$((i-1))]:-}"; [[ -z "$s" ]] && continue
            case "$cmd" in
                k) if kopia_copies; then pset "share|$s|mode" kopia; why "$s" user "" "set by you"
                   else say "  Kopia is off - '$s' stays local (to switch Kopia on: setup.sh again, step 3)"; fi ;;
                s) pset "share|$s|mode" snapshot; why "$s" user "" "set by you" ;;
                o) pset "share|$s|mode" off;      why "$s" user "" "set by you" ;;
                d) share_details "$s" ;;
            esac
        done
        _apply_P
    done

    # 2.55: a share at «local» where no snapshot is possible isn't backed up at all - said here, not only by the run
    for s in "${SH[@]}"; do
        inv_has_share "$s" && [[ "$(pget "share|$s|mode")" == "snapshot" ]] || continue
        [[ "${INV_METHOD[$s]:-}" == "live" || ( "$(pget "share|$s|method" auto)" == "live" && "${INV_METHOD[$s]:-}" == "snap" ) ]] || continue
        wrn_as share_no_snapshots "Share '$s' is set to a local snapshot but no snapshot is possible there ($(head -1 <<<"${INV_NOTE[$s]:-${INV_METHOD[$s]}}")) - it is not backed up; choose kopia (reads it live) or off" share "$s"
    done

    # Offer big folders in appdata-like shares
    if interactive; then
        for s in "${SH[@]}"; do
            [[ "$(pget "share|$s|mode")" == "kopia" ]] || continue
            local -a cand=()
            while IFS='|' read -r dir n; do [[ -n "$dir" ]] && cand+=( "$dir|$n" ); done < <(appdata_suggestions "$s")
            [[ ${#cand[@]} -lt 3 ]] && continue
            sub "Share '$s' holds container data"
            if ask_yn "  Show folder sizes to leave out big folders (caches, blockchains, media data)?" y; then
                local -A seen=()
                local k=0 b p bytes x slow sz
                local -a rows=()
                # Folders whose measuring takes longer than 60 s are very big:
                # they go to the top and show "> 60 s" instead of a number
                local SLOW=9000000000000000000
                for line in "${cand[@]}"; do
                    dir="${line%%|*}"; [[ -n "${seen[$dir]:-}" ]] && continue; seen[$dir]=1
                    bytes=0; slow=""
                    while IFS='|' read -r b _; do
                        [[ -z "$b" ]] && continue; p="${INV_BASE_PATH[$b]}/$s/$dir"
                        [[ -d "$p" ]] || continue
                        interactive && printf '  measuring /%-40s\r' "${dir:0:40}" >/dev/tty
                        x="$(timeout 60 du -sb "$p" 2>/dev/null)"
                        if (( $? == 124 )); then slow=1
                        else bytes=$(( bytes + $(awk '{s+=$1} END{print s+0}' <<<"$x") )); fi
                    done <<<"${INV_LOCS[$s]}"
                    [[ -n "$slow" ]] && bytes=$SLOW
                    rows+=( "$bytes|$dir|$(printf '%s\n' "${cand[@]}" | awk -F'|' -v d="$dir" '$1==d{print $2}' | paste -sd, -)" )
                done
                interactive && printf '%-60s\r' "" >/dev/tty
                mapfile -t rows < <(printf '%s\n' "${rows[@]}" | sort -t'|' -k1,1nr | head -15)
                thead "$(printf '  %-3s %10s  %-31s %s' No Size Folder Container)"
                for line in "${rows[@]}"; do
                    k=$((k+1)); IFS='|' read -r bytes dir n <<<"$line"
                    ignored_rel "$s" "$dir" && n="$n  (already ignored)"
                    if (( bytes == SLOW )); then sz="> 60 s"; else sz="$(human "$bytes")"; fi
                    trow "$(printf '  %-3s %10s  /%-30s %s' "$k" "$sz" "$dir/" "$n")"
                done
                ask "  Numbers Kopia should ignore (empty = none)" ""
                for k in $(expand_nums "$REPLY"); do
                    line="${rows[$((k-1))]:-}"; [[ -z "$line" ]] && continue
                    IFS='|' read -r _ dir _ <<<"$line"
                    plist_add "share|$s|kopia_ignore" "/$dir/"
                done
            fi
        done
    fi
    _apply_P
    share_known_all
}

# Kopia and what is new (2.21, lib/common.sh section 11): per app/VM share that goes to Kopia (2.37: the shares
# Unraid names for app configs and VMs - share_app) its top-level folders are recorded (kopia_known) - all of them
# the first time and when the share newly goes there (that is your decision for the whole share), afterwards what
# was known (a folder gone drops out) plus what you send there. A folder neither known nor left out nor an offsite
# app's/VM's is new: it waits, only local, until you decide (NEW_LIST, the plan's "waiting") - (2.38) unless its app or
# VM was set up before and is only local: then it stays local with it, nothing waits (KEPT_RULES). In a data share every
# folder goes with the share: nothing is recorded, a record from up to 2.36 stays as it is (never a change of its
# own). Never wakes a disk: a share whose part sleeps keeps its record, or gets its first one later.
# share_open_dirs <share>  -> (2.99.12) the top-level folders of the share that belong only to a new app or VM no decision of this --apply
# names, one per line: the first record takes in every folder that is there, and theirs went offsite with the share, unasked. None in a
# share that went offsite before: what lies there has its copy offsite already, and that goes on
share_open_dirs() {
    local s="$1" f c n t src r
    local -a known=()
    local -A open=() decided=()
    [[ "$MODE" == "apply" ]] && ! share_went_out "$s" || return 0
    mapfile -t known < <(old_list "docker|known")
    while IFS='|' read -r f c; do
        [[ -n "$f" ]] || continue
        if [[ -z "${OLD[docker|known]+x}" || "$c" == "$KOPIA_CONTAINER" ]] || in_list "$c" "${known[@]}"; then decided[$f]=1; else open[$f]=1; fi
    done < <(appdata_suggestions "$s")
    for n in "${VM_NAMES[@]}"; do
        while IFS='|' read -r t src _; do
            [[ -n "$t" && -n "$src" ]] && r="$(path_share "$src")" || continue
            [[ "${r%%|*}" == "$s" && "${r#*|}" == */* ]] || continue
            f="${r#*|}"; f="${f%%/*}"
            if old_has "vm|$n"; then decided[$f]=1; else open[$f]=1; fi
        done <<<"${VM_DISKS[$n]:-}"
    done
    for f in "${!open[@]}"; do [[ -n "${decided[$f]:-}" ]] || printf '%s\n' "$f"; done | LC_ALL=C sort
}
# share_went_out <share>  -> 0: it went offsite before this --apply: set to it (WAS_OUT, decisions_load), and something took copies - «main»
# as it was, or a target (whole: one that still waits for its repository took none). Not a target when «main» is switched on with this
# --apply: what lay on a USB disk so far would go to the cloud for the first time, and nobody was asked (N5)
declare -A WAS_OUT=(); WAS_MAIN=""
share_went_out() {
    [[ -n "${WAS_OUT[$1]:-}" ]] || return 1
    is_yes "$WAS_MAIN" && return 0
    is_yes "$KOPIA_ENABLED" && return 1
    setup_targets
    (( ${TGT_KOPIA_N:-0} + ${TGT_FILES_N:-0} > 0 ))
}
share_known_all() {
    local s n x k l b
    local -a left=()
    local -A first=()
    new_local_state_load
    for s in "${SH[@]}"; do
        k="share|$s|kopia_known"
        if [[ "$(pget "share|$s|mode")" != "kopia" ]] || ! kopia_copies || ! inv_has_share "$s" \
           || [[ "${WHY[$s]:-}" == "no longer exists"* ]]; then
            unset 'P[$k]'; continue
        fi
        # a data share: what settings.ini has stays as it is (taken over above; read, never acted on)
        share_app "$s" || continue
        share_top_live "$s"
        left=(); [[ -n "${P[$k]+x}" ]] || mapfile -t left < <(share_open_dirs "$s")
        if [[ -n "${P[$k]+x}" ]] && grep -Fxq '*' <<<"$(plist "$k")"; then
            :       # a collection: every folder goes, new ones too (by hand: list folders instead)
        elif [[ -n "${P[$k]+x}" ]]; then
            # recorded before: as it is; a folder that is gone drops out (only when every part is awake)
            P[$k]="$(plist "$k" | while IFS= read -r x; do
                [[ "$x" =~ ^/[^/]+/$ ]] || continue
                [[ "$SK_ASLEEP" == "yes" ]] || parts_share_away "$s" || in_list "${x:1:${#x}-2}" "${SK_DIRS[@]}" && printf '%s\n' "$x"
            done)"
        elif [[ "$SK_ASLEEP" == "yes" ]]; then
            unset 'P[$k]'
            share_open_rules "$s" "${left[@]}"
            hint_as share_asleep "Share '$s': a disk of it sleeps - which of its folders go to Kopia is recorded at a setup when it is awake (until then every folder goes there, new ones too)" share "$s"
        elif (( ${#SK_DIRS[@]} > UB_KNOWN_MAX )); then
            # very many folders at its top: a collection (films, photos) - a new folder there is the collection growing
            P[$k]="*"
            share_open_rules "$s" "${left[@]}"
            hint_as share_collection "Share '$s': ${#SK_DIRS[@]} folders at its top - a collection: every folder goes to Kopia, new ones too (kopia_known = *; list folders instead to have new ones wait)" \
                share "$s" n "${#SK_DIRS[@]}"
        else
            # the first record: what is there and not left out goes to Kopia (as it did so far) - but not what belongs to a new app
            # or VM alone that nothing was decided about: it waits, said below (new_folder_local)
            P[$k]="$(for n in "${SK_DIRS[@]}"; do share_rules_hide "$s" "$n" || in_list "$n" "${left[@]}" || printf '/%s/\n' "$n"; done)"
            first[$s]="$(printf '%s\n' "${left[@]}")"
            local nk; nk="$(plist "$k" | wc -l)"; nk="${nk//[!0-9]/}"
            hint_as share_recorded "Share '$s': $nk folder(s) recorded that go to Kopia - folders that appear later and belong to no app or VM, or to a new one, stay local until you decide" \
                share "$s" n "$nk"
        fi
    done
    _apply_P
    new_local_scan_live
    # a folder left out of the first record waits by itself - but not one whose new app also uses a folder that goes (top_owner_offsite
    # counts the app as offsite then, and its own folder went along): a rule for that one
    for s in "${!first[@]}"; do
        mapfile -t left < <(while IFS= read -r n; do
            [[ -n "$n" ]] && ! printf '%s\n' "${NEW_LIST[@]}" | grep -q -F -- "$s"$'\x1f'"$n"$'\x1f' && printf '%s\n' "$n"; done <<<"${first[$s]}")
        share_open_rules "$s" "${left[@]}"
    done
    (( ${#first[@]} == 0 )) || { _apply_P; new_local_scan_live; }
    (( ${#NEW_LIST[@]} )) || return 0
    if interactive; then
        sub "New folders - only in the local snapshots so far"
        for l in "${NEW_LIST[@]}"; do
            IFS=$'\x1f' read -r s n b _ <<<"$l"
            ask "  '$s/$n'${b:+ ($(human "$b"))} is new. k = local + Kopia, l = only local, Enter = decide later" ""
            case "$REPLY" in
                k) plist_add "share|$s|kopia_known" "/$n/" ;;
                l) plist_add "share|$s|kopia_ignore" "/$(new_rule_name "$n")/" ;;
            esac
        done
        _apply_P
        new_local_scan_live
    fi
    for l in "${NEW_LIST[@]}"; do
        IFS=$'\x1f' read -r s n b _ <<<"$l"
        hint_as new_folder_local "Share '$s': the new folder '$n'${b:+ ($(human "$b"))} stays local until you decide - Kopia leaves it out" \
            share "$s" folder "$n" size "${b:+$(human "$b")}"
    done
}

# share_open_rules <share> <folder...>  -> the same where no record holds them back (every folder goes: a disk asleep, a collection): a rule each
share_open_rules() {
    local s="$1" n list=""
    shift
    for n in "$@"; do
        [[ -n "$n" ]] && ! share_rules_hide "$s" "$n" || continue
        plist_add "share|$s|kopia_ignore" "/$(new_rule_name "$n")/"; list+="${list:+, }$n"
    done
    [[ -z "$list" ]] || hint_as folders_open "Share '$s': $list - new, and nothing was decided about it: it stays local, a rule leaves it out of Kopia" share "$s" list "$list"
}

declare -A NC_GROUP=()     # Nextcloud container -> the other containers of the same instance

##############################################################################
# Step 4: containers
##############################################################################
declare -A CT_STOP=() CT_WHY=()
declare -A CT_CODE=() CT_ARG=() CT_PREV=() CT_RISK=()   # the reason as a code (for user interfaces)
ctwhy() { CT_WHY[$1]="$4"; CT_CODE[$1]="$2"; CT_ARG[$1]="$3"; }   # ctwhy <container> <code> <value> <text>

container_needs_stop() { # sets CT_WHY; 0 = stop it
    local n="$1" src r s rel touched="" ign=""
    if [[ -n "${CT_VOLUMES[$n]}" ]]; then ctwhy "$n" volumes "" "has Docker volumes"; return 0; fi
    while IFS='|' read -r src _ _; do
        [[ -z "$src" ]] && continue
        [[ "$src" == "$UB_MNT"* ]] || continue
        r="$(path_share "$src")" || continue
        s="${r%%|*}"; rel="${r#*|}"
        if [[ "$s" == "*" ]]; then ctwhy "$n" binds_root "$src" "maps all of $src"; return 0; fi
        [[ "$(pget "share|$s|mode" off)" == "off" ]] && continue
        if ignored_rel "$s" "$rel"; then ign+="$s/$rel "; continue; fi
        touched+="$s${rel:+/$rel} "
    done <<<"${CT_BINDS[$n]:-}"
    if [[ -n "$touched" ]]; then ctwhy "$n" writes "${touched% }" "writes to ${touched% }"; return 0; fi
    if [[ -n "$ign" ]]; then ctwhy "$n" ignored "${ign% }" "data only in ignored paths (${ign% })"; return 1; fi
    ctwhy "$n" no_data "" "no backed-up data"; return 1
}

# Does the container belong to the Unraid Secretary Office (maps its folder)? The office
# writes only small files atomically (tmp + rename) and shows the run - it always keeps running.
# (Only the containers of the office's old Compose stack did; the plugin has none.)
is_office_container() { # is_office_container <name>
    local src office rel
    office="$(cd "$UB_DIR/.." && pwd -P)"
    office="${office#/mnt/*/}"
    while IFS='|' read -r src _ _; do
        [[ -z "$src" ]] && continue
        rel="${src#/mnt/*/}"
        [[ "$rel" == "$office" || "$rel" == "$office/"* ]] && return 0
    done <<<"${CT_BINDS[$1]:-}"
    return 1
}

# 2.64: Unraid's Docker service switched off (2.54) - no container can be looked at: what is stored for the apps ([docker]
# lists, dumps, Nextclouds with their same-instance line; [app] sections are kept since 2.19) stays exactly as stored, said
# once; up to 2.63 Apply dropped them (every container came back «new», kept running, without its dump)
docker_off_keep() {
    local k n
    for k in "${!OLD[@]}"; do [[ "$k" =~ ^(docker|dump|nextcloud)\| ]] && P[$k]="${OLD[$k]}"; done
    # the lists the page always sends (its apps step: no_stop, skip) are proposals even when settings.ini has none - as
    # with Docker on; up to 2.65 the office refused the page's draft (setup_bad_decisions docker|skip)
    for k in "docker|no_stop" "docker|skip"; do [[ -n "${P[$k]+x}" ]] || P[$k]=""; done
    while IFS= read -r n; do [[ -n "$n" ]] && NC_GROUP[$n]="$(nc_group_stored "$n")"; done <<<"$(old_names nextcloud)"
    old_has docker || [[ -n "$(old_names dump)$(old_names nextcloud)" ]] || return 0
    _apply_P
    hint_as docker_off_kept "Docker is switched off - what is set up for the apps stays as it is"
}

step_containers() {
    [[ "$DOCKER_SERVICE" == "yes" ]] || { docker_off_keep; return 0; }
    hdr "Containers"
    explain <<'TXT'
Why stop them? A running service has files half written, SQLite journals open,
caches not flushed. A snapshot of that is "crash-consistent" - like pulling the plug. Stopped,
it is clean. They are stopped only for the seconds of the snapshots, not while Kopia runs.
Proposal "keep running" when a container writes nothing that is backed up (its paths
lie in off shares or in folders Kopia ignores) - stopping it would gain nothing there.
Order: apps first, then databases, network containers last (e.g. a VPN whose
network others share); starting goes the other way round, databases only once they are "healthy".
Dumps: in addition to the snapshot a logical SQL dump - readable, restorable regardless
of the version, and checked right away before stopping (closing line, number of tables).
Nextcloud: maintenance mode before the dump, so that database and files match.
Docker volumes live in the Docker folder (system) - nobody backs that up.
TXT
    local n i t
    local -a run=()
    for n in "${CT_NAMES[@]}"; do [[ "${CT_RUNNING[$n]}" == "true" ]] && run+=( "$n" ); done
    say "  ${#CT_NAMES[@]} containers, ${#run[@]} running."

    # --- Stopping
    local had_cfg="no"; old_has "docker" && [[ "$HAVE_SETTINGS" == "yes" ]] && had_cfg="yes"
    # --apply: the decisions name all containers (known) - also at the first setup
    [[ "$MODE" == "apply" && -n "${OLD[docker|known]+x}" ]] && had_cfg="yes"
    local -a nostop=() known=()
    mapfile -t nostop < <(old_list "docker|no_stop")
    mapfile -t known  < <(old_list "docker|known")
    P[docker|no_stop]=""
    for n in "${CT_NAMES[@]}"; do
        [[ "$n" == "$KOPIA_CONTAINER" ]] && { CT_STOP[$n]="no"; ctwhy "$n" kopia "" "Kopia - always keeps running"; continue; }
        if is_office_container "$n"; then
            CT_STOP[$n]="no"; ctwhy "$n" office "" "Unraid Secretary Office - always keeps running"; continue
        fi
        if [[ "$had_cfg" == "yes" ]] && in_list "$n" "${known[@]}"; then
            if in_list "$n" "${nostop[@]}"; then CT_STOP[$n]="no"; else CT_STOP[$n]="yes"; fi
            CT_PREV[$n]=1
            if container_needs_stop "$n" && [[ "${CT_STOP[$n]}" == "no" ]]; then
                CT_RISK[$n]=1
                CT_WHY[$n]="as before; ${C_Y}CAREFUL${C_0} ${CT_WHY[$n]} - its snapshot is only crash-consistent"
            else
                CT_WHY[$n]="as before; ${CT_WHY[$n]}"
            fi
            continue
        fi
        # new since the last setup (2.21): keeps running until you decide - backup.sh doesn't stop it either
        if [[ "$had_cfg" == "yes" ]]; then
            CT_STOP[$n]="no"
            container_needs_stop "$n" && CT_RISK[$n]=1
            ctwhy "$n" new "" "new - keeps running until you decide"
            continue
        fi
        if container_needs_stop "$n"; then CT_STOP[$n]="yes"; else CT_STOP[$n]="no"; fi
        # Media servers keep running: stopping them would break running streams. Their
        # SQLite database in the snapshot is then only crash-consistent (usually enough).
        if [[ "${CT_STOP[$n]}" == "yes" ]] && is_media_server "${CT_IMAGE[$n]}"; then
            CT_STOP[$n]="no"; CT_RISK[$n]=1
            ctwhy "$n" media_server "${CT_ARG[$n]:-}" "media server - keeps running (streams); database in the snapshot only crash-consistent"
        fi
    done

    while :; do
        say ""
        thead "$(printf '  %-3s %-26s %-7s %-12s %s' No Container Running Backup Reason)"
        i=0
        for n in "${CT_NAMES[@]}"; do
            i=$((i+1))
            trow "$(printf '  %-3s %-26s %-7s ' "$i" "${n:0:26}" "$([[ ${CT_RUNNING[$n]} == true ]] && echo yes || echo no)")$([[ ${CT_STOP[$n]} == yes ]] && printf '%s' "${C_Y}stop${C_0}        " || printf '%s' "${C_G}keep running${C_0}") ${CT_WHY[$n]}"
        done
        interactive || break
        say "  ${C_D}s <no..> = stop   k <no..> = keep running   Enter = take it${C_0}"
        ask "Containers" ""
        [[ -z "$REPLY" ]] && break
        local cmd="${REPLY%% *}" rest="${REPLY#"${REPLY%% *}"}"
        for i in $(expand_nums "$rest"); do
            n="${CT_NAMES[$((i-1))]:-}"; [[ -z "$n" || "$n" == "$KOPIA_CONTAINER" ]] && continue
            case "$cmd" in s|a) CT_STOP[$n]="yes"; ctwhy "$n" user "" "set by you" ;; k|w) CT_STOP[$n]="no"; ctwhy "$n" user "" "set by you" ;; esac
        done
    done
    for n in "${CT_NAMES[@]}"; do
        [[ "$n" == "$KOPIA_CONTAINER" ]] && continue
        [[ "${CT_STOP[$n]}" == "no" ]] && plist_add "docker|no_stop" "$n"
    done
    # 2.60: the containers of a Compose stack brought down keep their place in the lists, as stored
    local -a downk=()
    down_keep_list "docker|no_stop"
    for n in "${DOWN_KEPT[@]}"; do plist_add "docker|no_stop" "$n"; done
    down_keep_list "docker|known"; downk=( "${DOWN_KEPT[@]}" )
    if [[ "$MODE" == "apply" ]]; then
        # --apply: what the decisions name is known - a container that came after the plan stays new (2.21)
        P[docker|known]="$(for n in "${CT_NAMES[@]}"; do in_list "$n" "${known[@]}" && printf '%s\n' "$n"; done; printf '%s\n' "${downk[@]}")"
    else
        P[docker|known]="$(printf '%s\n' "${CT_NAMES[@]}" "${downk[@]}")"
    fi
    # Kopia's container gone but kept (step_basis): its place among the known containers too - re-created, it is no «new»
    [[ -n "${KOPIA_GONE:-}" ]] && in_list "$KOPIA_GONE" "${known[@]}" && plist_add "docker|known" "$KOPIA_GONE"
    # apps the user chose not to back up (the office's apps step); only containers that still exist (or are down, 2.60)
    down_keep_list "docker|skip"
    P[docker|skip]="$(old_list "docker|skip" | while IFS= read -r n; do in_list "$n" "${CT_NAMES[@]}" && printf '%s\n' "$n"; done; printf '%s\n' "${DOWN_KEPT[@]}")"

    # 2.69: the apps stopped for the snapshot whose folders lie on a pool with almost no room (pool_low) - one warning
    # per pool; they stay stopped as chosen (backup.sh pool_room_check says why)
    local -A lowapps=()
    local b
    for n in "${CT_NAMES[@]}"; do
        [[ "$n" == "$KOPIA_CONTAINER" || "${CT_STOP[$n]:-}" != "yes" ]] && continue
        while IFS= read -r b; do [[ -n "$b" ]] && lowapps[$b]+="${lowapps[$b]:+, }$n"; done <<<"$(ct_low_pools "$n")"
    done
    for b in $(printf '%s\n' "${!lowapps[@]}" | LC_ALL=C sort); do
        pool_low "$b" || continue
        wrn_as pool_low_space "Pool '$b' has only $(human "$PL_FREE") free of $(human "$PL_SIZE") (below $(human "$PL_FLOOR")) - ${lowapps[$b]} keep their data there and are stopped for the snapshot: they may not start cleanly with so little room, and each snapshot keeps what they overwrite - make room on '$b'" \
            pool "$b" free_h "$(human_sp "$PL_FREE")" size_h "$(human_sp "$PL_SIZE")" floor_h "$(human_sp "$PL_FLOOR")" \
            apps "${lowapps[$b]}" n "$(tr ',' '\n' <<<"${lowapps[$b]}" | grep -c .)"
    done

    # 2.69: Kopia's own container - what it keeps in ANONYMOUS volumes (a template that doesn't bind a path its image declares
    # leaves it to Docker): every re-made container (an update, a template edit) gets new empty ones. 2.87.4: said only where
    # Kopia's own files lie in them - its config (the connection) or a repository -, not for /source, an empty /backups, the
    # cache or the logs (kopia_own_volumes, lib/common.sh). Named volumes stay over a re-make; bound paths say nothing
    local kv kpaths="" vd
    [[ -n "$KOPIA_CONTAINER" && -n "${CT_VOLUMES[$KOPIA_CONTAINER]:-}" ]] \
        && while IFS= read -r vd; do [[ -n "$vd" ]] && kpaths+="${kpaths:+, }$vd"; done < <(kopia_own_volumes "$KOPIA_CONTAINER")
    if [[ -n "$kpaths" ]]; then
        kv="$(tr ',' '\n' <<<"$kpaths" | grep -c .)"
        wrn_as kopia_volumes "Kopia's container '$KOPIA_CONTAINER' keeps $kpaths in anonymous Docker volumes - a re-made container (an update, a template edit) gets new empty ones and what was there is gone from Kopia (its connection in /app/config, a local repository in /backups). In its template map each of them to a folder in appdata" \
            app "$KOPIA_CONTAINER" paths "$kpaths" n "$kv"
    fi

    # --- Docker volumes
    local v vn vd vtxt
    for n in "${CT_NAMES[@]}"; do
        [[ -n "${CT_VOLUMES[$n]}" && "$n" != "$KOPIA_CONTAINER" ]] || continue
        vtxt=""
        while IFS='|' read -r vn vd; do
            [[ -z "$vn" ]] && continue
            if [[ "$vn" =~ ^[0-9a-f]{64}$ ]]; then vtxt+="anonymous at $vd, "; else vtxt+="$vn at $vd, "; fi
        done <<<"${CT_VOLUMES[$n]}"
        # 2.39: as a code with the volumes (name - "" for an anonymous one - and its path in the container); the office
        # tells a cache that fills itself again from real data
        wrn_code docker_volumes "$(jq -nc --arg app "$n" --arg v "${CT_VOLUMES[$n]}" '{app: $app, volumes: [$v | split("\n")[]
                | select(length > 0) | split("|") | {name: (if (.[0] | test("^[0-9a-f]{64}$")) then "" else .[0] end), target: (.[1] // "")}]}' 2>/dev/null || printf '{}')" \
            "'$n' uses Docker volumes (${vtxt%, }) - they live in the Docker folder (system) and are NOT in the backup."
        hint_as more "         Fix: in the template, map a path into a backed-up share (e.g. /mnt/user/appdata/$n)."
    done

    _apply_P
}

##############################################################################
# Step 5b: VMs
##############################################################################
declare -A VM_WHY=()      # why the proposal: agent | channel | no_agent | shut_off | cannot | previous

# vm_share_mode <name>  -> the mode of the share holding the VM's first disk ("" if none)
vm_share_mode() {
    local t s b fs ds share
    while IFS='|' read -r t s b fs ds share; do
        [[ -n "$t" && -n "$share" ]] && { pget "share|$share|mode" off; return; }
    done <<<"${VM_DISKS[$1]:-}"
}

# 2.64: the VM service switched off - libvirt can't be asked, nobody knows the VMs: every stored [vm] section stays exactly
# as stored (like a stopped container, 2.60), said once; the plan's settings_now and P then match, Apply changes nothing there
vms_off_keep() {
    local k n=0
    for k in "${!OLD[@]}"; do [[ "$k" == vm\|* ]] && P[$k]="${OLD[$k]}"; done
    n="$(old_names vm | sed '/^$/d' | wc -l)"
    (( n > 0 )) || return 0
    _apply_P
    hint_as vm_service_off_kept "The VM service is off - the settings of $n VM(s) stay as they are" n "$n"
}

step_vms() {
    [[ "$VM_SERVICE" == "yes" ]] || { vms_off_keep; return 0; }
    (( ${#VM_NAMES[@]} > 0 )) || return 0
    hdr "VMs"
    explain <<'TXT'
A VM's disks are files in a share (usually domains) and so in that share's snapshot. What
matters is how the VM is treated while the snapshot is taken:
  freeze    the guest agent (qemu-guest-agent in the VM) flushes and freezes its file
            systems for the seconds of the snapshot - the best result, the VM keeps running
  pause     the VM stops for those seconds, no guest agent needed - like pulling the plug,
            but no write is cut in half
  shutdown  shut down cleanly before and started again after - the safest, takes minutes
  none      keeps running - its disks are only crash-consistent
A VM whose disks lie in a dataset of its own (Unraid makes one per VM folder on ZFS) can be
left out (off) and can keep its snapshots longer or shorter than its share.
TXT
    local n i mode prep why
    for n in "${VM_NAMES[@]}"; do
        if old_has "vm|$n"; then why="previous"
        elif [[ "$HAVE_SETTINGS" == "yes" ]]; then why="new"       # since the last setup (2.21): not held until you decide
        elif [[ "${VM_SNAP[$n]}" != "yes" ]]; then why="cannot"
        elif [[ "${VM_AGENT[$n]}" == "yes" ]]; then why="agent"
        elif [[ "${VM_AGENT[$n]}" == "channel" ]]; then why="channel"
        elif [[ "${VM_STATE[$n]}" != "running" ]]; then why="shut_off"
        else why="no_agent"; fi
        VM_WHY[$n]="$why"
        if [[ "$MODE" == "apply" && "$why" != "previous" ]]; then      # 2.99.12: nothing decided (step_shares) - it stays new, not held
            VM_OPEN[$n]=1; why="new"
            hint_as vm_open "VM '$n' is new and nothing was decided about it - it stays as it is until you do" vm "$n"
        fi
        pinit "vm|$n|mode" "snapshot"
        case "$why" in
            agent|channel) prep="freeze" ;;
            new)           prep="none" ;;
            *)             prep="pause" ;;
        esac
        pinit "vm|$n|prepare" "$prep"
        pinit "vm|$n|retention" ""
        [[ -z "$(pget "vm|$n|retention")" || -z "${VM_OWN_DS[$n]}" ]] && unset 'P[vm|$n|retention]'
    done
    _apply_P
    while :; do
        say ""
        thead "$(printf '  %-3s %-24s %-9s %-7s %-9s %-9s %s' No VM State Agent Backup Prepare Disks)"
        i=0
        for n in "${VM_NAMES[@]}"; do
            i=$((i+1))
            local where="" t s b fs ds share
            while IFS='|' read -r t s b fs ds share; do [[ -n "$t" ]] && where+="${ds:-${b:-?}} "; done <<<"${VM_DISKS[$n]}"
            [[ -z "${VM_OWN_DS[$n]}" ]] && where+="(shared dataset) "
            [[ "${VM_SNAP[$n]}" != "yes" ]] && where+="(no snapshot: ${VM_SNAP[$n]}) "
            vm_unheld "$n" && where+="(no snapshot: btrfs subvolume) "
            trow "$(printf '  %-3s %-24s %-9s %-7s %-9s %-9s %s' "$i" "${n:0:24}" "${VM_STATE[$n]:0:9}" "${VM_AGENT[$n]}" \
                "$(pget "vm|$n|mode")" "$(pget "vm|$n|prepare")" "$where")"
        done
        interactive || break
        say "  ${C_D}f/p/s/n <no..> = freeze / pause / shutdown / none   o <no..> = off   b <no..> = back up   Enter = take it${C_0}"
        ask "VMs" ""
        [[ -z "$REPLY" ]] && break
        local cmd="${REPLY%% *}" rest="${REPLY#"${REPLY%% *}"}"
        for i in $(expand_nums "$rest"); do
            n="${VM_NAMES[$((i-1))]:-}"; [[ -z "$n" ]] && continue
            case "$cmd" in
                f) pset "vm|$n|prepare" freeze ;;
                p) pset "vm|$n|prepare" pause ;;
                s) pset "vm|$n|prepare" shutdown ;;
                n) pset "vm|$n|prepare" none ;;
                o) if [[ -n "${VM_OWN_DS[$n]}" ]]; then pset "vm|$n|mode" off
                   else say "  '$n' shares its dataset - it can't be left out on its own"; fi ;;
                b) pset "vm|$n|mode" snapshot ;;
            esac
        done
        _apply_P
    done
    for n in "${VM_NAMES[@]}"; do
        [[ "$(vm_share_mode "$n")" == "off" && "$(pget "vm|$n|mode")" != "off" ]] \
            && hint_as vm_share_off "VM '$n': its share is not backed up (mode=off) - the VM isn't either" vm "$n"
        [[ "${VM_SNAP[$n]}" == "yes" ]] || wrn_as "vm_no_snapshot_$(case "${VM_SNAP[$n]}" in block|live|missing) echo "${VM_SNAP[$n]}";; *) echo none;; esac)" \
            "VM '$n': $(case "${VM_SNAP[$n]}" in block) echo "a whole device as a disk";; live) echo "a disk on a file system without snapshots";; missing) echo "a disk file was not found";; *) echo "no disk";; esac) - no snapshot holds it" vm "$n"
        [[ "$(pget "vm|$n|mode")" != "off" ]] && vm_unheld "$n" && wrn_as vm_no_snapshot_subvol "VM '$n': the folder of a disk is a btrfs subvolume of its own, which the snapshot leaves out - not in the backup" vm "$n"
        # 2.60: a VM not running can't answer for its guest agent - freeze stays as it was set, checked when it runs
        [[ "$(pget "vm|$n|prepare")" == "freeze" && "${VM_STATE[$n]}" != "running" ]] && old_has "vm|$n" \
            && hint_as stopped_kept "$n: not running right now - checked when it runs; its settings stay as they are" name "$n"
        [[ "$(pget "vm|$n|prepare")" == "freeze" && "${VM_AGENT[$n]}" == "no" ]] \
            && wrn_as vm_freeze_no_agent "VM '$n': set to freeze, but its guest agent does not answer - a run pauses it instead" vm "$n"
    done
}

##############################################################################
# Step 6: databases (containers and Compose stacks) and Nextcloud
##############################################################################
# Where does a container's data lie? -> "appdata/mariadb", "volume:/data!", "in the container!"
ct_data_where() {
    local n="$1" src dst r out=""
    while IFS='|' read -r src dst _; do
        [[ -z "$src" ]] && continue
        r="$(path_share "$src")" || continue
        [[ "${r%%|*}" == "*" ]] && continue
        local rel="${r#*|}"
        out+="${r%%|*}${rel:+/$rel} "
    done <<<"${CT_BINDS[$n]:-}"
    local vn vd
    while IFS='|' read -r vn vd; do [[ -n "$vn" ]] && out+="volume:$vd! "; done <<<"${CT_VOLUMES[$n]:-}"
    [[ -z "$out" ]] && out="in the container! "
    printf '%s' "${out% }"
}

declare -a DB_ROWS=() DB_MISSING=() NC_ROWS=()   # for --plan
declare -A NC_DATA=()                            # Nextcloud container -> its datadirectory (inside the container)
step_databases() {
    [[ "$DOCKER_SERVICE" == "yes" ]] || return 0      # 2.64: kept as stored (docker_off_keep)
    hdr "Databases and Nextcloud"
    explain <<'TXT'
The search covers all containers - single ones as well as those from Compose stacks -
and also the stack files of the Compose Manager (that also finds database services
of stacks not running right now). A database is recognised by
  - environment variables the server image sets itself (PG_MAJOR, MARIADB_VERSION,
    MONGO_VERSION, REDIS_VERSION ...) - that also catches renamed or derived images,
  - the image name (mariadb, mysql, postgres, pgvecto-rs, mongo, redis ...),
  - the standard port (3306, 5432, 27017, 6379).
MariaDB/MySQL, Postgres and MongoDB get a logical dump before the snapshot:
readable, restorable regardless of the version, checked right away. Their files also lie
in the snapshot - cleanly, because the container is stopped for it.
Redis & co. are caches: no dump; whatever they keep on disk is in the snapshot.
Other databases (InfluxDB, CouchDB, ...) are backed up by the snapshot of the stopped container.
If the data lies in a Docker volume or only inside the container itself, it is gone after an
image update, or missing from the backup - that is marked.
TXT
    local n t r why where proposal i=0 svc stack img cname
    local -a rows=() dump_cands=()
    local -A dtype=()
    local -a known=(); mapfile -t known < <(old_list "docker|known")

    # Containers
    for n in "${CT_NAMES[@]}"; do
        r="$(ct_db "$n")"
        old_has "dump|$n" && r="$(old "dump|$n|type")|as before"
        [[ -z "$r" ]] && continue
        t="${r%%|*}"; why="${r#*|}"
        where="$(ct_data_where "$n")"
        case "$t" in
            mariadb|postgres|mongodb) proposal="dump"; dump_cands+=( "$n" ); dtype[$n]="$t" ;;
            cache) proposal="no dump (cache)" ;;
            *)     proposal="snapshot (container is stopped)" ;;
        esac
        [[ "${CT_RUNNING[$n]}" != "true" ]] && proposal+=", not running right now"
        in_list "$n" "${DOCKER_NO_STOP[@]}" && proposal+=", ${C_Y}keeps running during the snapshot${C_0}"
        stack="-"; [[ -n "${CT_PROJECT[$n]}" ]] && stack="${CT_PROJECT[$n]}/${CT_SERVICE[$n]}"
        rows+=( "$n|$stack|$t|$why|$where|$proposal" )
        DB_ROWS+=( "$n"$'\x1f'"$stack"$'\x1f'"$t"$'\x1f'"$why"$'\x1f'"$where" )
    done

    # Compose stacks: database services without a container
    compose_scan
    local -a missing=()
    for r in "${COMPOSE_DB[@]}"; do
        IFS='|' read -r stack svc img t why cname <<<"$r"
        compose_container "$stack" "$svc" "$cname" >/dev/null && continue
        missing+=( "$stack|$svc|$img|$t" )
        DB_MISSING+=( "$stack"$'\x1f'"$svc"$'\x1f'"$img"$'\x1f'"$t" )
    done

    if [[ ${#rows[@]} -eq 0 && ${#missing[@]} -eq 0 ]]; then
        hint_as no_databases "No databases found"
    else
        say ""
        thead "$(printf '  %-22s %-22s %-9s %-16s %-26s %s' Container Stack/service Kind "detected by" Data Proposal)"
        for r in "${rows[@]}"; do
            IFS='|' read -r n stack t why where proposal <<<"$r"
            [[ "$where" == *"!"* ]] && where="${C_R}${where}${C_0}"
            trow "$(printf '  %-22s %-22s %-9s %-16s ' "${n:0:22}" "${stack:0:22}" "$t" "${why:0:16}")$(printf '%-26s' "$where") $proposal"
        done
        for r in "${missing[@]}"; do
            IFS='|' read -r stack svc img t <<<"$r"
            [[ -n "${DOWN_SAID[$stack]:-}" ]] && continue      # 2.60: a stack brought down whose settings stay - said once
            wrn_as db_no_container "Stack '$stack': database service '$svc' ($t, $img) has no container - start the stack and run setup.sh again, then the dump is proposed" \
                stack "$stack" service "$svc" kind "$t" image "$img"
        done
    fi
    local e
    for e in "${COMPOSE_ERR[@]}"; do hint_as compose_unreadable "Compose stack ${e%%|*} could not be read: ${e#*|}" stack "${e%%|*}" error "${e#*|}"; done

    local dst
    while IFS= read -r n; do
        [[ -n "$n" ]] && ! in_list "$n" "${dump_cands[@]}" || continue
        # 2.60: its stack is only brought down - the dump stays as stored
        if ! in_list "$n" "${CT_NAMES[@]}" && dst="$(down_ct "$n")"; then
            P[dump|$n|type]="$(old "dump|$n|type")"; down_say "$dst"; continue
        fi
        wrn_as dump_gone "Dump for '$n' is in settings.ini, the container no longer exists - the entry is removed" name "$n"
    done <<<"$(old_names dump)"

    for n in "${dump_cands[@]}"; do
        local dflt="y"
        [[ "$HAVE_SETTINGS" == "yes" ]] && ! old_has "dump|$n" && in_list "$n" "${known[@]}" && dflt="n"
        if [[ "$MODE" == "apply" ]]; then old_has "dump|$n" && dflt="y" || dflt="n"; fi
        if ask_yn "  Dump of '$n' (${dtype[$n]})?" "$dflt"; then
            P[dump|$n|type]="${dtype[$n]}"
            ok_as dump_planned "'$n': ${dtype[$n]} dump before every snapshot" name "$n" type "${dtype[$n]}"
            if [[ "${CT_RUNNING[$n]}" == "true" ]]; then dump_probe "$n" "${dtype[$n]}"
            elif old_has "dump|$n"; then        # 2.60: set up before - the access test waits until it runs, the dump stays
                hint_as stopped_kept "$n: not running right now - checked when it runs; its settings stay as they are" name "$n"
            fi
        else
            unset 'P[dump|$n|type]'
        fi
    done

    # --- Nextcloud
    sub "Nextcloud"
    # Several containers can serve ONE Nextcloud (app + cron with a
    # shared config.php). They are recognised by the instanceid and
    # asked about together - backup.sh switches the maintenance mode only once.
    local found=0 occ u id g ndf val names
    local -a groups=() m=() kept=()
    local -A members=() occ_of=()
    for n in "${CT_NAMES[@]}"; do
        is_nextcloud_image "${CT_IMAGE[$n]}" || old_has "nextcloud|$n" || continue
        if [[ "${CT_RUNNING[$n]}" != "true" ]]; then
            # 2.60: whether it runs right now never changes what is stored for it - set up before, it stays as it is
            # (checked when it runs again); never set up, nothing to keep: said as before
            if old_has "nextcloud|$n"; then kept+=( "$n" )
            else wrn_as nextcloud_stopped "Nextcloud '$n' is not running - occ cannot be checked" name "$n"; fi
            continue
        fi
        occ=""
        for t in /var/www/html/occ /app/www/public/occ /config/www/nextcloud/occ /var/www/nextcloud/occ; do
            docker exec "$n" test -f "$t" 2>/dev/null && { occ="$t"; break; }
        done
        # 2.99.12: set up before and no answer now (paused, just starting, being updated): as when it is stopped - it stays as stored
        [[ -z "$occ" ]] && old_has "nextcloud|$n" && { kept+=( "$n" ); continue; }
        [[ -z "$occ" ]] && { hint_as nextcloud_no_occ "'$n' looks like Nextcloud but has no occ - skipped" name "$n"; continue; }
        u="$(docker exec "$n" stat -c %U "$occ" 2>/dev/null)"; [[ -z "$u" || "$u" == root || "$u" == UNKNOWN ]] && u="www-data"
        id="$(docker exec -u "$u" "$n" php "$occ" config:system:get instanceid 2>/dev/null | tr -d '\r')"
        [[ -z "$id" ]] && old_has "nextcloud|$n" && { kept+=( "$n" ); continue; }
        # where it keeps the files (for the office's warning when that share is backed up less than the app)
        NC_DATA[$n]="$(docker exec -u "$u" "$n" php "$occ" config:system:get datadirectory 2>/dev/null | tr -d '\r' | head -1)"
        found=1
        g="${id:-?$n}"
        [[ -z "${members[$g]:-}" ]] && groups+=( "$g" )
        members[$g]+="${members[$g]:+ }$n"
        occ_of[$n]="$occ"
    done
    for g in "${groups[@]}"; do
        read -r -a m <<<"${members[$g]}"
        names="$(printf "'%s' + " "${m[@]}")"; names="${names% + }"
        (( ${#m[@]} > 1 )) && hint_as nextcloud_shared "$names are the same Nextcloud (shared config.php) - one maintenance mode for all" names "$(printf '%s, ' "${m[@]}" | sed 's/, $//')"
        # Default "n" only when none is in settings.ini but all were already
        # known (so turned down on purpose). "continue" only when all of them
        # had it - otherwise the safe "abort" applies.
        ndf="n"; [[ "$HAVE_SETTINGS" == "yes" ]] || ndf="y"
        val="continue"
        for n in "${m[@]}"; do
            { old_has "nextcloud|$n" || ! in_list "$n" "${known[@]}"; } && ndf="y"
            [[ "$(old "nextcloud|$n|preexisting_maintenance" abort)" == "continue" ]] || val="abort"
        done
        if [[ "$MODE" == "apply" ]]; then
            ndf="n"; for n in "${m[@]}"; do old_has "nextcloud|$n" && ndf="y"; done
        fi
        NC_ROWS+=( "${m[*]}"$'\x1f'"${occ_of[${m[0]}]}"$'\x1f'"$val"$'\x1f'"true" )
        if ask_yn "  Put Nextcloud $names (occ ${occ_of[${m[0]}]}) into maintenance mode during dump and snapshot?" "$ndf"; then
            for n in "${m[@]}"; do
                P[nextcloud|$n|preexisting_maintenance]="$val"
                NC_GROUP[$n]="$(printf '%s\n' "${m[@]}" | grep -Fxv -- "$n" | paste -sd' ' -)"
            done
            ok_as nc_maintenance "$names: maintenance mode during the backup (occ ${occ_of[${m[0]}]})" names "$names"
        else
            for n in "${m[@]}"; do unset 'P[nextcloud|$n|preexisting_maintenance]' 'NC_GROUP[$n]'; done
        fi
    done
    # 2.60: the Nextclouds of a stack brought down (no container at all) stay as stored too
    while IFS= read -r n; do
        [[ -n "$n" ]] && ! in_list "$n" "${CT_NAMES[@]}" && down_ct "$n" >/dev/null && kept+=( "$n" )
    done <<<"$(old_names nextcloud)"
    nc_kept "${kept[@]}" && found=1
    (( found )) || hint_as no_nextcloud "No Nextcloud detected"
    _apply_P
}

# The stored line «the same Nextcloud as: a b» of a [nextcloud "<name>"] section in settings.ini (a comment setup.sh writes;
# the file as it is, also under --apply) -> "a b"
nc_group_stored() {
    [[ -f "$UB_SETTINGS" ]] || return 0
    awk -v want="[nextcloud \"$1\"]" '
        /^[[:space:]]*\[/ { sub(/^[[:space:]]+/, ""); sub(/[[:space:]]+$/, ""); sec = $0; next }
        sec == want && /^[[:space:]]*#[[:space:]]*the same Nextcloud as: / {
            sub(/^[[:space:]]*#[[:space:]]*the same Nextcloud as: /, ""); sub(/ \(shared config\.php\).*$/, ""); print; exit }' "$UB_SETTINGS"
}

# nc_kept <container...>: Nextclouds set up before whose container exists but isn't running right now (2.60): occ can't be
# asked, so nothing is checked - their settings stay exactly as stored (preexisting_maintenance, the same-instance line), the
# plan lists them as before with running false, said once per Nextcloud (hint stopped_kept). A container that is gone is not
# here (it is no container any more): it drops out as before. 1 = none
nc_kept() {
    (( $# )) || return 1
    local n o val names
    local -a m=()
    local -A seen=()
    for n in "$@"; do
        P[nextcloud|$n|preexisting_maintenance]="$(old "nextcloud|$n|preexisting_maintenance" abort)"
        NC_GROUP[$n]="$(nc_group_stored "$n")"
        nc_data_stored "$n"
    done
    for n in "$@"; do
        [[ -n "${seen[$n]:-}" ]] && continue
        m=( "$n" )
        for o in ${NC_GROUP[$n]}; do in_list "$o" "$@" && [[ -z "${seen[$o]:-}" && "$o" != "$n" ]] && m+=( "$o" ); done
        val="continue"
        for o in "${m[@]}"; do seen[$o]=1; [[ "${P[nextcloud|$o|preexisting_maintenance]}" == "continue" ]] || val="abort"; done
        NC_ROWS+=( "${m[*]}"$'\x1f'""$'\x1f'"$val"$'\x1f'"$( [[ "${CT_RUNNING[$n]:-}" == "true" ]] && echo true || echo false)" )
        names="$(printf '%s + ' "${m[@]}")"; names="${names% + }"
        if o="$(down_ct "$n")"; then down_say "$o"; continue; fi        # its stack brought down: said once for the stack
        # running, only not answering (2.99.12): said as that
        [[ "${CT_RUNNING[$n]:-}" != "true" ]] || { hint_as nextcloud_silent "$names: runs, but occ doesn't answer right now (paused, or just starting) - nothing checked, its settings stay as they are" name "$names"; continue; }
        hint_as stopped_kept "$names: not running right now - checked when it runs; its settings stay as they are" name "$names"
    done
    return 0
}

# Where a stopped Nextcloud keeps its files (2.60, for the office's warning): its config.php read on the host through the
# container's binds - only on a pool or disk that is awake (nothing woken), nothing asked of the container
nc_data_stored() {
    local n="$1" c hp where dir
    for c in /var/www/html/config/config.php /config/www/nextcloud/config/config.php /app/www/public/config/config.php /var/www/nextcloud/config/config.php; do
        hp="$(ct_host_path "$n" "$c")" || continue
        where="$(ub_path_where "$hp")" || continue
        [[ -f "$where" && ! -L "$where" ]] || continue
        dir="$(head -c 65536 -- "$where" 2>/dev/null | sed -n "s/.*'datadirectory'[[:space:]]*=>[[:space:]]*'\([^']*\)'.*/\1/p" | head -1)"
        [[ -n "$dir" ]] && NC_DATA[$n]="${dir%/}"
        return 0
    done
    return 0
}

dump_probe() { # a short access test, so that the first run does not fail on it
    local n="$1" t="$2" v
    case "$t" in
        mariadb)
            for v in MARIADB_ROOT_PASSWORD MYSQL_ROOT_PASSWORD MARIADB_PASSWORD MYSQL_PASSWORD; do
                docker exec "$n" sh -c "[ -n \"\${$v:-}\" ]" 2>/dev/null && { ok_as dump_access "'$n': access through \$$v" name "$n" var "$v"; return; }
            done
            wrn_as dump_no_password "'$n': no password in the environment variables - the dump will fail" name "$n" ;;
        postgres)
            if docker exec "$n" sh -c 'command -v pg_dumpall' >/dev/null 2>&1; then ok_as dump_tool "'$n': pg_dumpall present" name "$n" tool pg_dumpall
            else wrn_as dump_no_tool "'$n': pg_dumpall is missing in the container" name "$n" tool pg_dumpall; fi ;;
        mongodb)
            if docker exec "$n" sh -c 'command -v mongodump' >/dev/null 2>&1; then ok_as dump_tool "'$n': mongodump present" name "$n" tool mongodump
            else wrn_as dump_no_tool "'$n': mongodump is missing in the container - the dump will fail" name "$n" tool mongodump; fi ;;
    esac
}

##############################################################################
# Step 5: snapshots and general settings
##############################################################################
step_general() {
    hdr "Snapshots, retention, flash"
    explain <<'TXT'
ZFS "d w m": the d newest snapshots, plus the newest one of each of the last w calendar
weeks and of the last m months. Can be overridden per share (appdata e.g. 7 0 0 - Kopia
then provides the depth in time). Snapshots only cost what has changed since.
btrfs: one snapshot per disk and run, retention in days. Emergency brake: if the free
space falls below the limit, the oldest are deleted early. Browse them under
<view_root>/<disk> (symlinks - they hold no disk, the array stop stays free).
Flash: if /boot lies on ZFS, it is snapshotted and goes to Kopia as the source "_flash";
otherwise as a tar.gz into the backup place (kernel images and plugin packages left out -
Unraid downloads those again).
TXT
    inv_flash
    local havez=0 haveb=0 b
    for b in "${INV_BASES[@]}"; do
        [[ "${INV_BASE_FS[$b]}" == "zfs" ]] && havez=1
        [[ "${INV_BASE_FS[$b]}" == "btrfs" ]] && haveb=1
    done
    say "  Bases: $(for b in "${INV_BASES[@]}"; do printf '%s(%s) ' "$b" "${INV_BASE_FS[$b]}"; done)"
    if (( havez )); then
        ask "  Keep local ZFS snapshots: newest weekly monthly" "$(pget "zfs|retention")"
        [[ "$REPLY" =~ ^[0-9]+\ [0-9]+\ [0-9]+$ ]] && pset "zfs|retention" "$REPLY"
        ask "  Prefix of the ZFS snapshots" "$(pget "general|snap_prefix")"
        snap_prefix_ok "$REPLY" && pset "general|snap_prefix" "$REPLY"
    fi
    if (( haveb )); then
        ask "  Keep btrfs snapshots (days)" "$(pget "btrfs|keep_days")"; [[ "$REPLY" =~ ^[0-9]+$ ]] && pset "btrfs|keep_days" "$REPLY"
        ask "  btrfs: delete the oldest snapshots early below (GB free)" "$(pget "btrfs|min_free_gb")"; [[ "$REPLY" =~ ^[0-9]+$ ]] && pset "btrfs|min_free_gb" "$REPLY"
        if ask_yn "  Snapshot all btrfs array disks (for browsing), even without backed-up shares?" \
                  "$([[ $(pget "btrfs|snapshot_all") == yes ]] && echo y || echo n)"; then
            pset "btrfs|snapshot_all" yes
        else pset "btrfs|snapshot_all" no; fi
    fi
    if (( havez || haveb )); then
        # 2.28: a pool whose disks sleep at the run's time - woken by its snapshot (as before), or left out that night
        interactive && say "  Sleeping pools at night: woken for the snapshot (as before) - or left asleep: their shares are"
        interactive && say "  then left out that night (a share on a pool that sleeps every night is never backed up until it is"
        interactive && say "  awake at the run's time; the run warns after ${UB_ASLEEP_NIGHTS} nights in a row). The backup place is always woken."
        if ask_yn "  Leave sleeping pools asleep (their shares left out that night)?" \
                  "$([[ $(pget "general|asleep_pools") == skip ]] && echo y || echo n)"; then
            pset "general|asleep_pools" skip
        else pset "general|asleep_pools" wake; fi
    fi
    # 2.31: the office's default for new things is kept as it is - this terminal setup proposes as always (phase 2)
    if interactive && [[ "$(pget "general|preset_new" auto)" != "auto" ]]; then
        hint_as preset_new_kept "Mr. Backupsy's default for new things (preset_new = $(pget "general|preset_new")) stays - only his setup applies it; here every proposal is mine as always" value "$(pget "general|preset_new")"
    fi

    sub "Backup place (the packages of apps and VMs)"
    explain <<'TXT'
Every run writes a package per app and per VM to the backup place: templates or compose files,
the database dumps, the VM configuration (XML, NVRAM, TPM state) - small files, overwritten
every night; the big data stays in the snapshots. They need a backup share of their own - never
appdata: the dumps protect the databases in appdata; if they lay next to them, a failure of that
pool would take both. They go to <share>/unraid-backup (root only), in the office's share
UnraidSecretaryOffice to its folder backup/ (one folder per desk).
The packages keep their history in the snapshots of that share: it takes at least local
snapshots (better on a ZFS or btrfs pool), and should go to Kopia so the packages are offsite too.
TXT
    local ds sugg cand
    ds="$(pget "general|dumps_share")"
    # The office's own share, newly created: that is where the desks keep their data
    if [[ "$ds" != "$UB_OFFICE_SHARE" ]] && in_list "$UB_OFFICE_SHARE" "${SH[@]}" && ! old_has "share|$UB_OFFICE_SHARE"; then
        [[ -n "$ds" ]] && hint_as place_office_share "The office's share $UB_OFFICE_SHARE is new - proposed as the backup place instead of '$ds' (the next run moves the dumps)" share "$UB_OFFICE_SHARE" was "$ds"
        ds="$UB_OFFICE_SHARE"
    fi
    if [[ -z "$ds" ]]; then
        # a share made for backups: "Backups"/"Backup" first, then anything with "backup" in its name
        for cand in "${SH[@]}"; do [[ "${cand,,}" =~ ^backups?$ ]] && { sugg="$cand"; break; }; done
        if [[ -z "${sugg:-}" ]]; then
            for cand in "${SH[@]}"; do
                [[ "${cand,,}" == *backup* && "${cand,,}" != *timemachine* && "${cand,,}" != *time_machine* ]] && { sugg="$cand"; break; }
            done
        fi
        ds="${sugg:-}"
    fi
    while :; do
        ask "  Share for the backup place" "$ds"
        ds="$REPLY"
        # its snapshots keep the packages' history: at least a local snapshot - proposed here; decisions
        # from the office that switch it off are refused below (settings.ini is then not written)
        if [[ -n "$ds" && "$MODE" != "apply" && "$(pget "share|$ds|mode" off)" == "off" ]] && in_list "$ds" "${SH[@]}" \
           && [[ -z "$(dumps_share_problem "$ds" snapshot)" ]]; then
            pset "share|$ds|mode" snapshot; _apply_P
            why "$ds" backup_place "" "the backup place - its snapshots keep the packages' history"
            hint_as place_snapshot "Share '$ds' holds the backup place: proposed as a local snapshot (its snapshots keep the packages' history)" share "$ds"
        fi
        local prob; prob="$(dumps_share_problem "$ds" "$(pget "share|$ds|mode" off)")"
        [[ -z "$prob" ]] && break
        bad_as "place_$prob" "$(dumps_share_text "$prob" "$ds")" share "$ds"
        interactive || break
    done
    pset "general|dumps_share" "$ds"
    if [[ -z "${prob:-}" ]]; then
        ok_as backup_place "Backup place: $(dumps_path "$ds")" share "$ds" path "$(dumps_path "$ds")"
        kopia_copies && [[ "$(pget "share|$ds|mode")" != "kopia" ]] \
            && wrn_as place_not_kopia "Backup place '$ds' does not go to Kopia (mode=$(pget "share|$ds|mode")) - the packages would stay local only; set the share to kopia" share "$ds" mode "$(pget "share|$ds|mode")"
        [[ "$(share_method "$ds")" == "live" ]] \
            && wrn_as place_no_history "Backup place '$ds' lies on a file system without snapshots - its packages would keep no history, only the newest state; choose a share on a ZFS or btrfs pool" share "$ds"
    fi

    sub "Flash ($UB_BOOT)"
    local fm
    if [[ -n "$FLASH_DATASET" ]]; then
        say "  $UB_BOOT lies on ZFS ($FLASH_DATASET) - snapshot possible"
        fm="$(old "flash|mode" snapshot)"
        # 2.87.4: what a snapshot of the flash does - only where there can be one (up to 2.87.3 also beside «/boot is vfat -
        # an archive», the two contradicting each other: the tester of 1.99.8)
        if is_yes "$KOPIA_ENABLED"; then
            hint_as flash_snapshot_kopia "snapshot = ZFS snapshot of $UB_BOOT, goes to Kopia as the source '_flash'"
        else
            hint_as flash_snapshot_local "snapshot = local ZFS snapshot only (Kopia is off); tar = archive in the backup place"
        fi
    else
        say "  $UB_BOOT is ${FLASH_FS:-?} - backed up as an archive in the backup place"
        fm="$(old "flash|mode" tar)"; [[ "$fm" == "snapshot" ]] && fm="tar"
    fi
    ask "  Back up the flash: snapshot | tar | off" "$fm"
    case "$REPLY" in snapshot|tar|off) fm="$REPLY" ;; esac
    [[ "$fm" == "snapshot" && -z "$FLASH_DATASET" ]] && { wrn_as flash_tar "snapshot needs ZFS - taking tar"; fm="tar"; }
    pset "flash|mode" "$fm"
    pinit "flash|kopia_ignore" "$(printf '%s\n' '/bz*' '/EFI*/' '/previous/' '/config/plugins/nvidia-driver/')"
    pinit "flash|tar_exclude"  "$(printf '%s\n' './bz*' './previous' './config/plugins/*/packages')"

    sub "VM configuration (libvirt.img)"
    if mountpoint -q /etc/libvirt; then
        say "  libvirt.img is mounted at /etc/libvirt: XML, NVRAM and TPM state of all VMs"
        hint_as libvirt_tar "tar = its contents every night as a whole in the backup place (server/libvirt.tar.gz); each VM's own configuration goes to its package either way"
        pinit "libvirt|mode" tar
    else
        say "  VM service off - nothing to back up"
        pinit "libvirt|mode" off
    fi
    ask "  Back up the VM configuration: tar | off" "$(pget "libvirt|mode")"
    case "$REPLY" in tar|off) pset "libvirt|mode" "$REPLY" ;; esac
    _apply_P
}

##############################################################################
# Step 5c: partners (since 2.27)
##############################################################################
# The [partner "<id>"] sections are the Team Lead's pairing, never the setup's choice: taken from its pairs
# (data/partner/pairs.json, the pairs this office sends to - partner_pairs_load), or, without that file, as
# settings.ini (or the sections --forget kept) has them. The units - [share|vm "<n>"] partner = <id>, [general]
# partner_place = <id> - are the user's, from the decisions (the level «local + partner» in Mr. Backupsy's setup);
# kept only for a partner that exists, a unit that is one dataset of its own (partner_unit_dataset) and that the run
# snapshots (not off). Since 2.42 nothing is asked of the pairs beyond their sections: the partner's door takes any
# unit up to its quota (2.29-2.41 a unit no partner had agreed to was not_agreed here and skipped by the run).
declare -A PARTNER_OKU=() PARTNER_WHYU=()     # unit -> yes/no, why not (the plan's partner_ok / partner_why)
declare -A PARTNER_LEFTU=()                   # 2.74: unit -> its child datasets that stay here ("<dataset>|<folder>|<owner>" lines; partner_left;
                                              # 2.76: for any of its partners - owner vm:<n> | app:<n> when that unit doesn't take it)
PARTNER_SOURCE="none"                         # pairs | settings | none
pu_app_folder() { if [[ -n "${OLD[app|$1|folder]+x}" ]]; then printf '%s\n' "${OLD[app|$1|folder]}"; else plist "app|$1|folder"; fi; }
declare -A ANEW=() ANEW_N=()                  # 2.45: gone partner id -> the pair made anew, how many of its units went there

step_partners() {
    local id k u n s line nm addr port rate keep units
    local -A pair=()
    ANEW=(); ANEW_N=()
    PARTNER_OKU=(); PARTNER_WHYU=(); PARTNER_LEFTU=()
    local -A left_told=()
    for k in "${!P[@]}"; do [[ "$k" == partner\|* ]] && unset 'P[$k]'; done
    if partner_pairs_load; then
        PARTNER_SOURCE="pairs"
        for line in "${PAIRS[@]}"; do
            IFS='|' read -r id nm addr port rate units <<<"$line"
            [[ -n "${pair[$id]:-}" ]] && continue
            pair[$id]=1
            pset "partner|$id|name" "$nm"; pset "partner|$id|address" "$addr"
            pset "partner|$id|port" "$port"; pset "partner|$id|rate_mbit" "$rate"
        done
        # 2.45: a gone partner paired anew (the same address, or one of the host keys the ended pair had - partner/ended.json,
        # written when a partnership is ended at the Team Lead; 2.47: else the one pair of its name): its units go to the new
        # pair (ANEW), said once below
        while IFS= read -r id; do
            [[ -n "$id" && -z "${pair[$id]:-}" ]] || continue
            n="$(partner_anew_match "$id" "$(old "partner|$id|address")" "$(old "partner|$id|name")")"
            if [[ -n "$n" ]]; then ANEW[$id]="$n"; ANEW_N[$id]=0
            else hint_as partner_gone "Partner '$(old "partner|$id|name" "$id")' ($id) is no longer paired at the Team Lead - its section and its units go" partner "$(old "partner|$id|name" "$id")"; fi
        done < <(old_names partner)
    else
        while IFS= read -r id; do
            partner_id_ok "$id" || continue
            pair[$id]=1
            for k in name address port rate_mbit; do [[ -n "${OLD[partner|$id|$k]+x}" ]] && P[partner|$id|$k]="${OLD[partner|$id|$k]}"; done
        done < <(old_names partner)
        (( ${#pair[@]} )) && PARTNER_SOURCE="settings"
    fi
    _apply_P
    # unit_ok <unit>: PARTNER_OKU / PARTNER_WHYU - one dataset of its own (partner_unit_dataset); since 2.42 nothing else
    # 2.74: a child dataset that is no unit of its own no longer keeps a share here - it goes without it (PARTNER_LEFTU)
    unit_ok() {
        if ! partner_unit_dataset "$1"; then PARTNER_OKU[$1]="no"; PARTNER_WHYU[$1]="$PU_WHY"; return 0; fi
        PARTNER_OKU[$1]="yes"; PARTNER_LEFTU[$1]=""
        return 0
    }
    # left_hint <unit> <partner id>: each child dataset that stays here when the unit goes to that partner (2.76: asked
    # per partner, once every unit's partners are decided - a VM's or app's own dataset stays when its unit doesn't take
    # it there), said once per dataset and partner; PARTNER_LEFTU[unit] gathers them over its partners
    left_hint() {
        local c f o nm kind="${1%%:*}" pn
        [[ "$kind" == place ]] && nm="$(pget "general|dumps_share")" || nm="${1#*:}"
        pn="$(pget "partner|$2|name" "$2")"
        partner_unit_dataset "$1" "$2" || return 0
        while IFS='|' read -r c f o; do
            [[ -n "$c" ]] || continue
            [[ $'\n'"${PARTNER_LEFTU[$1]:-}" == *$'\n'"$c|"* ]] || PARTNER_LEFTU[$1]+="$c|$f|$o"$'\n'
            [[ -z "${left_told[$c|$2]:-}" ]] || continue
            left_told[$c|$2]=1
            if [[ -n "$o" ]]; then
                hint_as partner_child_left_owner "Share '$nm': its dataset $c ($f) is ${o}'s own, which doesn't take it to partner $pn - it stays here, the rest goes to partner $pn" name "$nm" folder "$f" dataset "$c" partner "$pn" owner "${o#*:}"
            elif [[ "$kind" == app ]]; then
                hint_as partner_child_left_app "App '$nm': the dataset $c ($f) inside its own dataset is no unit of its own - it stays here, the rest of the app goes to partner $pn" name "$nm" folder "$f" dataset "$c" partner "$pn"
            elif [[ "$kind" == vm ]]; then
                hint_as partner_child_left_vm "VM '$nm': the dataset $c ($f) inside its own dataset is no unit of its own - it stays here, the rest of the VM goes to partner $pn" name "$nm" folder "$f" dataset "$c" partner "$pn"
            elif [[ "$kind" == place ]]; then
                hint_as partner_child_left_place "The backup place ($nm): its dataset $c ($f) is no unit of its own - it stays here, the rest goes to partner $pn" name "$nm" folder "$f" dataset "$c" partner "$pn"
            else
                hint_as partner_child_left_share "Share '$nm': its dataset $c ($f) belongs to no app or VM - it stays here, the rest of the share goes to partner $pn" name "$nm" folder "$f" dataset "$c" partner "$pn"
            fi
        done <<<"$PU_LEFT"
        return 0
    }
    # keep_ids <key> <unit> <off 1/0>: the key's partners that exist - none for a unit that can't travel or is off
    keep_ids() {
        local key="$1" unit="$2" off="$3" v out=""
        [[ -n "${OLD[$key]+x}" || -n "${P[$key]+x}" ]] || return 0
        local was
        while IFS= read -r v; do
            [[ -n "$v" ]] || continue
            was="$v"; [[ -n "${ANEW[$v]:-}" ]] && v="${ANEW[$v]}"
            if [[ -z "${pair[$v]:-}" ]]; then continue
            elif [[ "${PARTNER_OKU[$unit]}" != "yes" ]]; then hint_as "partner_cannot_${unit%%:*}" "${unit}: not one dataset of its own (${PARTNER_WHYU[$unit]}) - it can't go to partner $(pget "partner|$v|name" "$v")" \
                name "${unit#*:}" partner "$(pget "partner|$v|name" "$v")" pwhy "${PARTNER_WHYU[$unit]}"; continue
            elif [[ "$off" == 1 ]]; then hint_as "partner_off_${unit%%:*}" "${unit}: not backed up (off) - nothing of it goes to partner $(pget "partner|$v|name" "$v")" \
                name "${unit#*:}" partner "$(pget "partner|$v|name" "$v")"; continue; fi
            [[ "$was" != "$v" ]] && ANEW_N[$was]=$(( ${ANEW_N[$was]:-0} + 1 ))
            grep -Fxq -- "$v" <<<"$out" || out+="$v"$'\n'
        done < <(if [[ -n "${OLD[$key]+x}" ]]; then printf '%s\n' "${OLD[$key]}"; else printf '%s\n' "${P[$key]}"; fi)
        if [[ -n "$out" ]]; then P[$key]="${out%$'\n'}"; else unset 'P[$key]'; fi
    }
    for s in "${SH[@]}"; do
        unit_ok "share:$s"
        keep_ids "share|$s|partner" "share:$s" "$([[ "$(pget "share|$s|mode" off)" == off ]] && echo 1 || echo 0)"
    done
    for n in "${VM_NAMES[@]}"; do
        unit_ok "vm:$n"
        s="$(vm_share_mode "$n")"
        keep_ids "vm|$n|partner" "vm:$n" "$([[ "$(pget "vm|$n|mode" snapshot)" == off || "${s:-off}" == off ]] && echo 1 || echo 0)"
    done
    # 2.45: an app whose folder is a dataset of its own ([app] folder from the decisions - pu_app_folder)
    while IFS= read -r n; do
        [[ -n "$n" ]] || continue
        unit_ok "app:$n"
        keep_ids "app|$n|partner" "app:$n" 0
    done < <(for k in "${!OLD[@]}" "${!P[@]}"; do [[ "$k" =~ ^app\|(.+)\|partner$ ]] && printf '%s\n' "${BASH_REMATCH[1]}"; done | LC_ALL=C sort -u)
    unit_ok place
    keep_ids "general|partner_place" place 0
    _apply_P
    # 2.76: what stays here per unit and partner - asked once every unit's partners are decided (an app's own dataset
    # in a share stays when the app doesn't go to that partner)
    for id in $(printf '%s\n' "${!pair[@]}" | LC_ALL=C sort); do
        while IFS= read -r u; do
            [[ -n "$u" && "${PARTNER_OKU[$u]:-}" == "yes" ]] && left_hint "$u" "$id"
        done < <(partner_units "$id")
    done
    unset -f keep_ids unit_ok left_hint
    for id in "${!ANEW[@]}"; do
        n="${ANEW[$id]}"
        if (( ${ANEW_N[$id]:-0} > 0 )); then
            hint_as partner_anew "Partner '$(old "partner|$id|name" "$id")' ($id) was paired anew as '$(pget "partner|$n|name" "$n")' ($n) - its ${ANEW_N[$id]} unit(s) go to the new partnership" \
                partner "$(old "partner|$id|name" "$id")" new "$(pget "partner|$n|name" "$n")" n "${ANEW_N[$id]}"
        else
            hint_as partner_gone "Partner '$(old "partner|$id|name" "$id")' ($id) is no longer paired at the Team Lead - its section and its units go" partner "$(old "partner|$id|name" "$id")"
        fi
    done
    (( ${#pair[@]} )) || return 0
    sub "Partners"
    for id in "${!pair[@]}"; do
        local units
        units="$(partner_units "$id" | paste -sd' ')"
        say "  $(pget "partner|$id|name" "$id") ($id, $(pget "partner|$id|address"):$(pget "partner|$id|port" 22)$( (( $(num_of "$(pget "partner|$id|rate_mbit")") > 0 )) && echo ", at most $(pget "partner|$id|rate_mbit") Mbit/s")): ${units:-nothing yet}"
        [[ -f "$UB_PARTNER_DIR/$id.key" ]] || wrn_as partner_no_key "Partner $(pget "partner|$id|name" "$id"): its key is missing ($UB_PARTNER_DIR/$id.key) - pair anew at the Team Lead" partner "$(pget "partner|$id|name" "$id")"
    done
    hint_as partner_how "What goes to a partner is the level «local + partner» per share and VM in Mr. Backupsy's setup; only ZFS datasets of their own travel, the partner's door takes any of them up to its quota"
    if [[ "${PARTNER_OKU[place]}" != "yes" ]]; then hint_as place_partner_cannot "The backup place is not a dataset of its own (${PARTNER_WHYU[place]}) - it can't go to a partner" pwhy "${PARTNER_WHYU[place]}"; fi
    return 0
}

##############################################################################
# Step 6: Kopia
##############################################################################
KOPIA_MAIN=-1          # index of the mapping that covers mount_root
KOPIA_POLICY_READY="no"
KOPIA_FAIL=""          # why the Kopia part did not get through (code, for --plan)
KOPIA_GONE=""          # Kopia's container settings.ini names, not there and kept (step_basis)
KOPIA_PROBE=""         # live test: 0 = ok, 1 = the container sees nothing, 2 = not possible

step_kopia() {
    hdr "Setting up Kopia"
    if ! is_yes "$KOPIA_ENABLED"; then
        KOPIA_FAIL="off"
        hint_as kopia_off "Kopia is off - skipped. To switch it on: setup.sh again, step 3."
        return 0
    fi
    if [[ "$DOCKER_SERVICE" == "no" ]]; then          # 2.54: Kopia runs in a container - the environment step said why
        KOPIA_FAIL="docker_off"
        return 0
    fi
    explain <<'TXT'
Mapping: Kopia only needs <mount_root>, access mode "Read Only - Slave".
- Read Only: Kopia cannot change anything at the sources.
- Slave: at its start the container gets a copy of the mount view. But backup.sh
  mounts the snapshots only at night, AFTER the container started. Without slave Kopia
  would see only empty folders there (without slave Kopia would have to restart every night).
  With slave the host passes new mounts and unmounts on into the running container -
  in this direction only.
- Bind mounts arrive WRITABLE in the container despite "remount,ro". backup.sh therefore
  creates them in a private area, makes them ro there and only then moves them.
Live test: setup.sh mounts a tiny tmpfs and checks whether the container sees it.
Identity (user@host): sources belong to it. If it changes (e.g. hostname =
container id after re-creating), new sources start from zero - thanks to deduplication
the data is not uploaded again, but the history is separate.
Policies: one on <mount_root> (retention, "manual only", ignores, compression),
every share inherits it and carries only its differences (own ignores, own retention) -
the ignores only as long as it has none of its own: Kopia doesn't merge the lists.
"Manual only", so that the Kopia server never starts the sources itself - in the daytime
the folders would be empty. one-file-system=false, so that child datasets come along.
TXT
    plan_build
    if [[ ${#PLAN_KOPIA[@]} -eq 0 && "$PLAN_FLASH" != "snapshot" && ${#PLAN_KITEMS[@]} -eq 0 ]]; then
        KOPIA_FAIL="no_shares"; hint_as kopia_no_shares "No share goes to Kopia - Kopia part skipped"; return 0
    fi

    # --- Container
    local c n cands=()
    c="$(pget "kopia|container" "")"
    if [[ -n "${KOPIA_GONE:-}" && "$c" == "$KOPIA_GONE" ]]; then
        KOPIA_FAIL="container_gone"
        wrn_as kopia_container_gone "Kopia's container '$c' is gone - kept in settings.ini: re-create it from its template (Docker > Add Container, template '$c'), then look again. Until then nothing goes offsite" name "$c"
        return 1
    fi
    if [[ -z "$c" ]] || ! in_list "$c" "${CT_NAMES[@]}"; then
        for n in "${CT_NAMES[@]}"; do is_kopia_image "${CT_IMAGE[$n]}" && cands+=( "$n" ); done
        if [[ ${#cands[@]} -eq 0 ]]; then
            KOPIA_FAIL="no_container"; bad_as kopia_no_container "No Kopia container found (image with 'kopia' in its name)"; return 1
        elif [[ ${#cands[@]} -gt 1 ]]; then
            say "  Several Kopia containers: ${cands[*]}"
            ask "  Which one backs up this backup" "${cands[0]}"; c="$REPLY"
        else c="${cands[0]}"; fi
    fi
    pset "kopia|container" "$c"; _apply_P
    in_list "$c" "${CT_NAMES[@]}" || { KOPIA_FAIL="no_container"; bad_as kopia_container_missing "Container '$c' does not exist" name "$c"; return 1; }
    ok_as kopia_container_ok "Container '$c' (${CT_IMAGE[$c]})" name "$c" image "${CT_IMAGE[$c]}"
    [[ "${CT_RUNNING[$c]}" == "true" ]] || { KOPIA_FAIL="not_running"; bad_as kopia_not_running "'$c' is not running - please start it and run 'setup.sh --kopia' again" name "$c"; return 1; }

    # --- Mapping
    sub "Path mapping"
    kopia_mounts_load
    local i
    TROW=0
    for i in "${!KM_SRC[@]}"; do
        trow "$(printf '    %-28s -> %-22s %-3s %s' "${KM_SRC[$i]}" "${KM_DST[$i]}" "$([[ ${KM_RW[$i]} == true ]] && echo rw || echo ro)" "${KM_PROP[$i]:-rprivate}")"
    done
    local legacy="$UB_MNT/backup-snapshots"
    if [[ "$MOUNT_ROOT" != "$legacy" ]] && ! k_map "$MOUNT_ROOT" && k_map "$legacy"; then
        # The snapshots move to /mnt/addons only once Kopia sees them there; the container
        # path stays the same, so the Kopia sources (and their history) stay the same too
        wrn_as kopia_legacy_mapping "The Kopia container still maps $legacy - so the snapshots stay there for now. In the Kopia template change only the Host Path to $MOUNT_ROOT (the Container Path stays), then set up again" \
            old "$legacy" new "$MOUNT_ROOT"
        pset "general|mount_root" "$legacy"; _apply_P
    fi
    if ! k_map "$MOUNT_ROOT"; then
        KOPIA_FAIL="no_mapping"; bad_as kopia_no_mapping "No mapping covers $MOUNT_ROOT" root "$MOUNT_ROOT"
        kopia_old_root_load                 # 2.87.4: the Container Path of the repository's sources so far (the plan's old_root)
        mapping_help; return 1
    fi
    KOPIA_MAIN=$KMAP_IDX
    local msrc="${KM_SRC[$KOPIA_MAIN]}" mdst="${KM_DST[$KOPIA_MAIN]}"
    if [[ "$msrc" == "$MOUNT_ROOT" && "$mdst" == "$MOUNT_ROOT" ]]; then ok_as kopia_mapping_same "$MOUNT_ROOT -> $MOUNT_ROOT (the same paths inside and outside)" root "$MOUNT_ROOT"
    elif [[ "$msrc" == "$MOUNT_ROOT" ]]; then ok_as kopia_mapping "$MOUNT_ROOT -> $mdst (Kopia sources are called $mdst/<share>)" root "$MOUNT_ROOT" dst "$mdst"
    else hint_as kopia_wide_mapping "$MOUNT_ROOT is reached through the wider mapping $msrc -> $mdst - that works, only $MOUNT_ROOT is needed" root "$MOUNT_ROOT" src "$msrc" dst "$mdst"; fi
    case "${KM_PROP[$KOPIA_MAIN]}" in
        slave|rslave) ok_as kopia_propagation "Propagation ${KM_PROP[$KOPIA_MAIN]}" prop "${KM_PROP[$KOPIA_MAIN]}" ;;
        shared|rshared) ok_as kopia_propagation_shared "Propagation ${KM_PROP[$KOPIA_MAIN]} (slave is enough)" prop "${KM_PROP[$KOPIA_MAIN]}" ;;
        *) KOPIA_FAIL="propagation"; bad_as kopia_propagation_bad "Propagation '${KM_PROP[$KOPIA_MAIN]:-rprivate}' - new snapshot mounts stay invisible to Kopia" prop "${KM_PROP[$KOPIA_MAIN]:-rprivate}"
           mapping_help; return 1 ;;
    esac
    [[ "${KM_RW[$KOPIA_MAIN]}" == "true" ]] && wrn_as kopia_mapping_rw "The mapping is writable - access mode 'Read Only - Slave' recommended" \
                                             || ok_as kopia_mapping_ro "The mapping is read-only"
    for i in "${!KM_SRC[@]}"; do
        [[ $i -eq $KOPIA_MAIN ]] && continue
        [[ "${KM_SRC[$i]}" == "$UB_MNT"/* ]] || continue
        hint_as kopia_other_mapping "Another data mapping ${KM_SRC[$i]} -> ${KM_DST[$i]} - $UB_NAME does not need it; Kopia sources of your own may (see below)" src "${KM_SRC[$i]}" dst "${KM_DST[$i]}"
    done

    # --- Live test of the mount propagation
    kopia_probe_propagation; local pr=$?; KOPIA_PROBE=$pr
    case $pr in
        0) ok_as kopia_probe_ok "Live test: a new mount under $MOUNT_ROOT appears in the container at once" root "$MOUNT_ROOT" ;;
        1) KOPIA_FAIL="probe"; bad_as kopia_probe_unseen "Live test: the container does NOT see new mounts under $MOUNT_ROOT - restart it (something was mounted over its folders since it started, as installing Unassigned Devices does); if it stays so, re-create it" root "$MOUNT_ROOT"; return 1 ;;
        *) wrn_as kopia_probe_failed "Live test not possible (the tmpfs mount under $MOUNT_ROOT failed)" root "$MOUNT_ROOT" ;;
    esac

    # --- Read-only for sub-mounts too?
    kopia_mountinfo_load
    local mp rwlist=""
    for mp in "${!KMI[@]}"; do
        [[ "$mp" == "$mdst" || "$mp" == "$mdst/"* ]] || continue
        [[ ",${KMI[$mp]}," == *",rw,"* ]] && rwlist+="$mp "
    done
    if [[ -n "$rwlist" && "${KM_RW[$KOPIA_MAIN]}" != "true" ]]; then
        wrn_as kopia_submounts_rw "Writable inside the container despite a read-only mapping: $rwlist" paths "${rwlist% }"
        hint_as more "Docker applies 'ro' to sub-mounts too only from version 25 and kernel 5.12; disks mounted later (Unassigned Devices) stay writable"
    elif [[ "${KM_RW[$KOPIA_MAIN]}" != "true" ]]; then
        ok_as kopia_submounts_ro "All sub-mounts are read-only inside the container"
    fi

    # --- Repository
    sub "Repository"
    if ! kopia_status_load; then
        # 2.99.9: connected, but its storage doesn't answer (up to 2.99.8 «not connected - connect in the KopiaUI»: a new
        # repository over a good one). Its own words name addresses: only in the log
        if [[ "$KOPIA_UNREACHABLE" == "yes" ]]; then
            KOPIA_FAIL="unreachable"; bad_as kopia_unreachable "Kopia knows its repository but can't reach it - storage, network, address or key"
            hint_as kopia_unreachable_wait "Don't connect anew: once the storage answers again, everything goes on as before."
            return 1
        fi
        KOPIA_FAIL="no_repo"; bad_as kopia_no_repo "Kopia is not connected to a repository (or 'kopia' does not answer inside the container)"
        hint_as kopia_connect "Connect in the KopiaUI, then 'setup.sh --kopia'. setup.sh deliberately creates no connection."
        return 1
    fi
    ok_as kopia_connected "Kopia $KOPIA_VERSION, connected as $KOPIA_ID, storage: ${KOPIA_STORAGE:-?}" version "$KOPIA_VERSION" id "$KOPIA_ID" storage "${KOPIA_STORAGE:-?}"
    hint_as kopia_config "Config: $KOPIA_CONFIG_FILE" file "$KOPIA_CONFIG_FILE"
    if [[ "$KOPIA_HOST" =~ ^[0-9a-f]{12}$ ]]; then
        wrn_as kopia_host_container_id "The hostname in the repository is a container id ($KOPIA_HOST) - after re-creating the container all sources would be 'foreign'." host "$KOPIA_HOST" container "$c"
        hint_as more "Set it in the KopiaUI or: docker exec $c kopia repository set-client --hostname=<name>"
    fi
    local old_id; old_id="$(old "kopia|identity" "")"
    [[ -n "$old_id" && "$old_id" != "$KOPIA_ID" ]] && wrn_as kopia_identity_changed "The identity was $old_id so far - new snapshots end up in new sources" old "$old_id" new "$KOPIA_ID"
    pset "kopia|identity" "$KOPIA_ID"
    if [[ "$KOPIA_SERVER_UID" == "0" ]]; then
        ok_as kopia_root "The Kopia server runs as root - script and server share cache and logs without permission trouble"
    else
        KOPIA_FAIL="not_root"; bad_as kopia_not_root "The Kopia server runs as UID $KOPIA_SERVER_UID - backup.sh does NOT start Kopia like this" uid "$KOPIA_SERVER_UID"
        explain <<'TXT'
Snapshots have to run as root, otherwise every file that belongs only to its owner
is missing (Nextcloud data, database folders, ...). Kopia writes to cache and logs
on every call; root creates folders with permissions 0700 there. The server (UID 99) can
then no longer open the repository - "permission denied" in the KopiaUI, also for
your own scheduled sources.
Fix, once: Docker > kopia > Edit:  PUID = 0,  PGID = 0  > Apply.
Then server and script run as the same user; root can read the existing files.
Until then setup.sh calls Kopia as the server's UID, so that nothing else breaks.
TXT
        local cdir n
        cdir="$(docker exec "$c" cat "$KOPIA_CONFIG_FILE" 2>/dev/null | jq -r '.caching.cacheDirectory // empty')"
        [[ -n "$cdir" && "$cdir" != /* ]] && cdir="$(dirname "$KOPIA_CONFIG_FILE")/$cdir"
        if [[ -n "$cdir" ]]; then
            n="$(docker exec "$c" find "$cdir" -uid 0 2>/dev/null | wc -l)"
            (( n > 0 )) && wrn_as kopia_cache_root "The server cache $cdir already holds $n entries owned by root - the server has trouble with that already; fixed by PUID=0" dir "$cdir" n "$n"
        fi
    fi

    # --- Policies
    kopia_policies_load
    sub "Policies"
    say "  Policy on $(k_path "$MOUNT_ROOT") - all shares inherit it, per share only the difference is stored:"
    say "  Retention:"
    say "    latest $(pget "kopia|keep_latest")  hourly $(pget "kopia|keep_hourly")  daily $(pget "kopia|keep_daily")  weekly $(pget "kopia|keep_weekly")  monthly $(pget "kopia|keep_monthly")  annual $(pget "kopia|keep_annual")"
    say "  Compression: $(pget "kopia|compression")   (inherit = as set globally in Kopia)"
    say "  Schedule: manual only - Kopia never starts these sources itself"
    say "  Global ignores: $(plist "kopia|ignore" | paste -sd' ' -)"
    if interactive && ! ask_yn "  Leave it like this?" y; then
        local f
        for f in keep_latest keep_hourly keep_daily keep_weekly keep_monthly keep_annual; do
            ask "    $f" "$(pget "kopia|$f")"; [[ "$REPLY" =~ ^([0-9]+|inherit)$ ]] && pset "kopia|$f" "$REPLY"
        done
        ask "    compression (inherit, none, zstd, zstd-fastest, s2-default, ...)" "$(pget "kopia|compression")"
        [[ "$REPLY" =~ ^[a-z0-9-]+$ ]] && pset "kopia|compression" "$REPLY"
        ask "    Global ignores (separated by spaces)" "$(plist "kopia|ignore" | paste -sd' ' -)"
        P[kopia|ignore]="$(tr ' ' '\n' <<<"$REPLY" | sed '/^$/d')"
        hint_as compression_new "Compression only applies to newly uploaded data; existing blobs stay as they are."
    fi
    _apply_P; plan_build
    KOPIA_POLICY_READY="yes"
}

# (2.87.4) the Container Path: the one the repository's sources of this identity were made under (kopia_old_root_load - a
# new server with the old repository), else the mapping's there (its access mode is what's wrong), else /uso
mapping_help() {
    local cp="/uso"
    say ""
    say "  ${C_B}How to set up the mapping (Unraid > Docker > $KOPIA_CONTAINER > Edit):${C_0}"
    say "    Add another Path, Port, Variable, Label or Device > Config Type: Path"
    if [[ -n "${KOPIA_OLD_ROOT:-}" ]]; then
        cp="$KOPIA_OLD_ROOT"
        say "      Container Path:  $cp   (the sources in your repository were made under it: $cp/<share>,"
        say "                       $cp/.apps/<app> - with another path every source starts anew beside the old ones)"
    elif (( KOPIA_MAIN >= 0 )) && [[ -n "${KM_DST[$KOPIA_MAIN]:-}" ]]; then
        cp="${KM_DST[$KOPIA_MAIN]}"
        say "      Container Path:  $cp   (as it is - Kopia's sources are named after it)"
    else
        say "      Container Path:  $cp   (any path - Kopia names its sources after it: $cp/<share>, $cp/.apps/<app>;"
        say "                       changing it later makes new sources - in the same repository nothing is uploaded"
        say "                       twice, but every file is read once more, and the old sources keep their history"
        say "                       under the old names until you remove them in Kopia)"
    fi
    say "      Host Path:       $MOUNT_ROOT"
    say "      Access Mode:     Read Only - Slave   (not just 'Read Only' - without slave"
    say "                       the running container sees no new snapshot mounts)"
    say "    Apply. Then: setup.sh --kopia"
}

##############################################################################
# Step 7: writing and applying
##############################################################################
w_kv()   { printf '%s = %s\n' "$1" "$2"; }
w_list() { local k="$1" v; while IFS= read -r v; do [[ -n "$v" ]] && printf '%s = %s\n' "$k" "$v"; done < <(plist "$2"); }
w_c()    { printf '# %s\n' "$@"; }

# settings.ini as it would be written now (to stdout) - write_settings stores it,
# settings_pending compares it with the file on disk
settings_render() {
    local s n
    {
        echo "###############################################################################"
        echo "# $UB_NAME - settings.ini for $(pget "general|server")"
        echo "# Written by setup.sh $UB_VERSION on $(date '+%Y-%m-%d %H:%M'). Can be changed by hand, then:"
        echo "#   setup.sh --check    check it"
        echo "#   setup.sh --kopia    align the Kopia policies"
        echo "# Another setup.sh run takes over all values but writes the comments anew."
        echo "#"
        echo "# Format: [section] or [type \"name\"], below it  key = value"
        echo "# Lists: the key several times. Comments only on lines of their own (# or ;)."
        echo "###############################################################################"
        echo
        echo "[general]"
        w_c "Name in the notifications"
        w_kv server "$(pget "general|server")"
        w_c "Where the snapshots are mounted during the run: <mount_root>/<share>"
        w_kv mount_root "$(pget "general|mount_root")"
        w_c "Browse btrfs snapshots: <view_root>/<disk> (symlinks, they hold no disk)"
        w_kv view_root "$(pget "general|view_root")"
        w_c "ZFS snapshots are called <prefix>YYYYMMDD-HHMM; only this prefix is cleaned up"
        w_c "(with the default uso-backup- also the older unraidbackup-... ones, by the same retention)"
        w_kv snap_prefix "$(pget "general|snap_prefix")"
        w_c "Subfolder for btrfs snapshots on every btrfs disk/btrfs pool"
        w_kv btrfs_snap_dir "$(pget "general|btrfs_snap_dir")"
        w_c "How many logs to keep (number of runs)"
        w_kv keep_logs "$(pget "general|keep_logs")"
        w_c "A backup share of its own for the packages of apps and VMs: <share>/unraid-backup (never appdata);"
        w_c "its snapshots keep their history"
        w_kv dumps_share "$(pget "general|dumps_share")"
        w_c "At least this much space (GB) must be free in the backup place"
        w_kv min_free_gb "$(pget "general|min_free_gb")"
        w_c "yes = snapshots stay mounted until the next run. Then also a"
        w_c "User Script 'At Stopping of Array' with: backup.sh --unmount"
        w_kv keep_mounts "$(pget "general|keep_mounts")"
        w_c "Notification on success too (yes/no)"
        w_kv notify_success "$(pget "general|notify_success")"
        w_c "Sleeping pools at the run's time: wake = woken for the snapshot (default); skip = left out that night"
        w_c "(their shares are not snapshotted, nothing of them goes to Kopia; a warning after ${UB_ASLEEP_NIGHTS} nights in a row)"
        if [[ "$(pget "general|asleep_pools")" == "skip" || "${ORIG_ASLEEP_SET:-}" == "yes" ]]; then
            w_kv asleep_pools "$(pget "general|asleep_pools" wake)"
        fi
        w_c "Mr. Backupsy's default for new things (a share, app, VM or folder that came after the last setup):"
        w_c "auto = my proposals, they wait for your decision (default); local = local only; kopia = local + Kopia."
        w_c "Only the office's setup applies it, at its next Apply - backup.sh never reads it"
        if [[ "$(pget "general|preset_new" auto)" != "auto" || "${ORIG_PRESET_SET:-}" == "yes" ]]; then
            w_kv preset_new "$(pget "general|preset_new" auto)"
        fi
        if [[ -n "$(plist "general|partner_place")" ]]; then
            w_c "The backup place's dataset goes to these partners too (the id of a [partner] section, several times)"
            w_list partner_place "general|partner_place"
        fi
        echo
        echo "[zfs]"
        w_c "Local ZFS snapshots: newest weekly monthly (can be overridden per share)"
        w_kv retention "$(pget zfs\|retention)"
        echo
        echo "[btrfs]"
        w_kv keep_days "$(pget btrfs\|keep_days)"
        w_c "Below this much free space (GB) the oldest snapshots are deleted early"
        w_kv min_free_gb "$(pget btrfs\|min_free_gb)"
        w_c "yes = all btrfs array disks get snapshots (for browsing), even without a Kopia share"
        w_kv snapshot_all "$(pget btrfs\|snapshot_all)"
        echo
        echo "[drift]"
        w_c "New shares matching one of these patterns are not reported by backup.sh"
        w_list ignore "drift|ignore"
        w_c "Report the same drift again after this many days"
        w_kv remind_days "$(pget drift\|remind_days)"
        echo
        echo "[docker]"
        w_c "all = stop all running containers for the snapshot (except no_stop and Kopia)"
        w_c "none = stop none (dumps + crash-consistent snapshots only)"
        w_kv stop "$(pget docker\|stop)"
        w_kv stop_timeout "$(pget docker\|stop_timeout)"
        w_list no_stop "docker|no_stop"
        w_c "Apps not backed up on purpose: keep running like no_stop, no dump, Kopia leaves their folders out"
        w_list skip "docker|skip"
        w_c "Containers present at the last setup.sh - backup.sh reports everything else as new"
        w_list known "docker|known"
        echo
        echo "[flash]"
        w_c "snapshot = ZFS snapshot of /boot to Kopia, tar = archive in the backup place (flash/), off = nothing"
        w_kv mode "$(pget flash\|mode)"
        w_list kopia_ignore "flash|kopia_ignore"
        w_list tar_exclude "flash|tar_exclude"
        echo
        echo "[libvirt]"
        w_c "All of libvirt.img (XML, NVRAM, TPM state, networks): tar = archive in the backup place (server/), off = nothing"
        w_c "(each VM's own configuration goes to its package either way)"
        w_kv mode "$(pget libvirt\|mode tar)"
        echo
        echo "[kopia]"
        w_c "yes = shares with mode=kopia go offsite; no = local snapshots and dumps only"
        w_kv enabled "$(pget "kopia|enabled" yes)"
        w_kv container "$(pget "kopia|container")"
        w_c "Identity as the repository said at the last setup.sh (user@host)"
        w_kv identity "$(pget "kopia|identity")"
        w_c "Retention in Kopia (number or inherit)"
        for n in keep_latest keep_hourly keep_daily keep_weekly keep_monthly keep_annual; do w_kv "$n" "$(pget "kopia|$n")"; done
        w_c "inherit = like the global Kopia policy; otherwise none, zstd, zstd-fastest, s2-default, ..."
        w_kv compression "$(pget "kopia|compression")"
        w_c "Ignore rules for all sources"
        w_list ignore "kopia|ignore"
        local first_partner="yes"
        while IFS= read -r n; do
            [[ -z "$n" ]] && continue
            if [[ "$first_partner" == "yes" ]]; then
                first_partner="no"
                echo
                echo "# --- Partner offices (the Team Lead's pairs) ----------------------------------"
                w_c "Each night the run sends its ZFS snapshots of the shares, VMs and the backup place that name a"
                w_c "partner (partner = <id>) to that office, through its door (ssh). The key and known_hosts are"
                w_c "$UB_PARTNER_DIR/<id>.key and <id>.known - never in this file."
                w_c "name, address, port: the partner office as paired; rate_mbit: at most so many Mbit/s, 0 = unlimited"
            fi
            echo
            echo "[partner \"$n\"]"
            w_kv name "$(pget "partner|$n|name" "$n")"
            w_kv address "$(pget "partner|$n|address")"
            w_kv port "$(pget "partner|$n|port" 22)"
            w_kv rate_mbit "$(pget "partner|$n|rate_mbit" 0)"
        done < <(printf '%s\n' "${!P[@]}" | sed -n 's/^partner|\([0-9a-f]\{8\}\)|address$/\1/p' | LC_ALL=C sort)
        while IFS= read -r n; do
            [[ -z "$n" ]] && continue
            echo
            echo "[nextcloud \"$n\"]"
            [[ -n "${NC_GROUP[$n]:-}" ]] && w_c "the same Nextcloud as: ${NC_GROUP[$n]} (shared config.php) - maintenance mode only once"
            w_c "abort = abort the run if maintenance mode was already on; continue = back up anyway"
            w_kv preexisting_maintenance "$(pget "nextcloud|$n|preexisting_maintenance" abort)"
        done < <(printf '%s\n' "${!P[@]}" | sed -n 's/^nextcloud|\(.*\)|preexisting_maintenance$/\1/p' | sort)
        while IFS= read -r n; do
            [[ -z "$n" ]] && continue
            echo
            echo "[dump \"$n\"]"
            w_kv type "$(pget "dump|$n|type")"
        done < <(printf '%s\n' "${!P[@]}" | sed -n 's/^dump|\(.*\)|type$/\1/p' | sort)
        local first_vm="yes"
        while IFS= read -r n; do
            [[ -z "$n" ]] && continue
            # a VM that is gone drops out - unless the VM service is off (then nobody knows)
            [[ "$VM_SERVICE" == "yes" ]] && ! in_list "$n" "${VM_NAMES[@]}" && continue
            [[ -n "${VM_OPEN[$n]:-}" ]] && continue
            if [[ "$first_vm" == "yes" ]]; then
                first_vm="no"
                echo
                echo "# --- VMs ----------------------------------------------------------------------"
                w_c "mode       snapshot = in its share's snapshot, off = its own dataset left out"
                w_c "prepare    freeze (guest agent) | pause | shutdown | none - for the seconds of the snapshot"
                w_c "retention  own local ZFS retention 'newest weekly monthly' (only with a dataset of its own)"
            fi
            echo
            echo "[vm \"$n\"]"
            w_kv mode "$(pget "vm|$n|mode" snapshot)"
            w_kv prepare "$(pget "vm|$n|prepare" none)"
            [[ -n "$(pget "vm|$n|retention")" ]] && w_kv retention "$(pget "vm|$n|retention")"
            if [[ "$(pget "vm|$n|kopia")" == "yes" ]]; then
                w_kv kopia yes
                w_list folder "vm|$n|folder"
                [[ -n "$(pget "vm|$n|kopia_retention")" ]] && w_kv kopia_retention "$(pget "vm|$n|kopia_retention")"
                w_list kopia_ignore "vm|$n|kopia_ignore"
            fi
            w_list partner "vm|$n|partner"
        done < <(printf '%s\n' "${!P[@]}" | sed -n 's/^vm|\(.*\)|mode$/\1/p' | sort)
        local first_app="yes"
        while IFS= read -r n; do
            [[ -z "$n" ]] && continue
            # 2.45: or a partner unit; 2.75: or its folder alone (a dataset of its own in a share that goes to a partner,
            # the app itself at another level - up to 2.74 that folder never landed and the Apply list showed it every time)
            [[ "$(pget "app|$n|kopia")" == "yes" || -n "$(plist "app|$n|partner")" || -n "$(plist "app|$n|folder")" ]] || continue
            if [[ "$first_app" == "yes" ]]; then
                first_app="no"
                echo
                echo "# --- Apps with a Kopia source, a partner or a dataset of their own -----------"
                w_c "kopia            yes = its folders and its package are a Kopia source of their own: <container path>/.apps/<name>"
                w_c "                 (the shares leave those folders out; VMs: the same keys in their [vm] section)"
                w_c "folder           <share>/<folder> it keeps data in (several times); alone: the app's own dataset there"
                w_c "kopia_retention  its own 'latest hourly daily weekly monthly annual' (missing = as in [kopia])"
                w_c "kopia_ignore     Kopia ignore rule relative to its source: /<share>/<folder>/... (several times)"
            fi
            echo
            echo "[app \"$n\"]"
            [[ "$(pget "app|$n|kopia")" == "yes" ]] && w_kv kopia yes
            w_list folder "app|$n|folder"
            w_list partner "app|$n|partner"
            [[ -n "$(pget "app|$n|kopia_retention")" ]] && w_kv kopia_retention "$(pget "app|$n|kopia_retention")"
            w_list kopia_ignore "app|$n|kopia_ignore"
        done < <(printf '%s\n' "${!P[@]}" | sed -n 's/^app|\(.*\)|\(kopia\|partner\|folder\)$/\1/p' | LC_ALL=C sort -u)
        echo
        echo "# --- Shares -------------------------------------------------------------------"
        w_c "mode             kopia = snapshot + Kopia, snapshot = local snapshot only, off = nothing"
        w_c "retention        local ZFS snapshots 'newest weekly monthly'"
        w_c "kopia_retention  Kopia retention of its own 'latest hourly daily weekly monthly annual'"
        w_c "                 (missing = as in [kopia]; single values may also be 'inherit')"
        w_c "method           auto | live  (live = without a snapshot: bind /mnt/user/<share> read-only)"
        w_c "kopia_ignore     Kopia ignore rule relative to the share (several times)"
        w_c "kopia_known      a top-level folder that goes to Kopia (several times; empty = none yet) - a folder"
        w_c "                 neither known nor ignored is new: only local until you decide (* or no line: every folder goes)"
        w_c "exclude_dataset  child dataset neither snapshotted nor backed up (several times)"
        w_c "partner          its dataset goes to that partner office too (a [partner] id, several times)"
        w_c "id, locations    from setup.sh - spot renames and moves"
        for s in "${SH[@]}"; do
            [[ "${WHY[$s]:-}" == "no longer exists"* ]] && continue
            share_name_ok "$s" || continue
            [[ -n "${SH_OPEN[$s]:-}" ]] && continue
            echo
            echo "[share \"$s\"]"
            w_kv mode "$(pget "share|$s|mode")"
            [[ -n "$(pget "share|$s|retention")" ]] && w_kv retention "$(pget "share|$s|retention")"
            [[ -n "$(pget "share|$s|kopia_retention")" ]] && w_kv kopia_retention "$(pget "share|$s|kopia_retention")"
            # A share that by nature can only go live gets method = live - that confirms
            # the choice and backup.sh does not report it as drift every night
            if [[ "$(pget "share|$s|mode")" != "off" && "${INV_METHOD[$s]:-}" == "live" ]]; then
                w_kv method live
            elif [[ "$(pget "share|$s|method" auto)" != "auto" ]]; then
                w_kv method "$(pget "share|$s|method")"
            fi
            w_list kopia_ignore "share|$s|kopia_ignore"
            if [[ -n "${P[share|$s|kopia_known]+x}" ]]; then
                if [[ -n "$(plist "share|$s|kopia_known")" ]]; then w_list kopia_known "share|$s|kopia_known"
                else echo "kopia_known ="; fi
            fi
            w_list exclude_dataset "share|$s|exclude_dataset"
            w_list partner "share|$s|partner"
            if parts_render "$s"; then       # 2.87: a part of it is missing - as they were
                [[ -n "$(old "share|$s|id")" ]] && w_kv id "$(old "share|$s|id")"
                [[ -n "$(old "share|$s|locations")" ]] && w_kv locations "$(old "share|$s|locations")"
            elif inv_has_share "$s" && [[ "${INV_METHOD[$s]}" != "none" ]]; then
                w_kv id "${INV_ID[$s]}"
                w_kv locations "$(inv_locnames "$s")"
            fi
        done
    }
}

# What Apply would really change in settings.ini: key lines only in the file
# today (-) or only in the new one (+), each with its section. JSON list.
settings_pending() {
    [[ -f "$UB_SETTINGS" ]] || { echo '[]'; return 0; }
    local new="$UB_STATE/.settings.pending.$$"
    settings_render >"$new" 2>/dev/null || { rm -f "$new"; echo '[]'; return 0; }
    local keyed='NR == 1 {sub(/^\357\273\277/, "")}
                 /^[[:space:]]*([#;]|$)/ {next}
                 /^\[/ {sec=$0; next}
                 {gsub(/^[[:space:]]+|[[:space:]]+$/, ""); print sec "\t" $0}'
    comm -3 <(LC_ALL=C awk "$keyed" "$UB_SETTINGS" | LC_ALL=C sort -u) <(LC_ALL=C awk "$keyed" "$new" | LC_ALL=C sort -u) \
        | awk -F'\t' '{ if ($1 == "") print "+\t" $2 "\t" $3; else print "-\t" $1 "\t" $2 }' \
        | jq -Rn '[inputs | split("\t") | {op: .[0], section: (.[1] | ltrimstr("[") | rtrimstr("]")), line: .[2]}]'
    rm -f "$new"
}

write_settings() {
    local tmp="$UB_SETTINGS.tmp.$$" prob
    prob="$(dumps_share_problem "$(pget "general|dumps_share")" "$(pget "share|$(pget "general|dumps_share")|mode" off)")"
    if [[ -n "$prob" ]]; then
        bad_as settings_place_bad "$(dumps_share_text "$prob" "$(pget "general|dumps_share")") - settings.ini is not written" share "$(pget "general|dumps_share")" problem "$prob"
        return 1
    fi
    settings_render >"$tmp" || { bad_as settings_tmp_failed "Cannot write $tmp" path "$tmp"; return 1; }

    # Cross-check: the new file must load without errors
    local keep_cfg; keep_cfg="$(declare -p CFG)"; keep_cfg="${keep_cfg/declare -A/declare -gA}"
    if ! UB_SETTINGS="$tmp" cfg_load "$tmp" || ! cfg_validate; then
        local e errs; errs="$(printf '%s; ' "${CFG_ERRORS[@]}")"
        bad_as settings_invalid "The settings.ini written has errors:" errors "${errs%; }"; for e in "${CFG_ERRORS[@]}"; do say "    $e"; done
        mv "$tmp" "$UB_STATE/settings.ini.broken.$TS"; eval "$keep_cfg"; return 1
    fi
    if [[ -f "$UB_SETTINGS" ]]; then
        cp -a "$UB_SETTINGS" "$UB_STATE/settings.ini.$TS"
        ls -1t "$UB_STATE"/settings.ini.[0-9]* 2>/dev/null | tail -n +11 | xargs -r rm -f
    fi
    mv "$tmp" "$UB_SETTINGS"
    WRITTEN="yes"
    rm -f "$UB_STATE/partners-kept.ini"            # the partner sections --forget kept are in settings.ini again
    # the backup place changed: the next run moves the dumps so far (state/dumps-previous)
    local was now
    was="$(dumps_path "$ORIG_DUMPS_SHARE")"; now="$(dumps_path "$(pget "general|dumps_share")")"
    if [[ -n "$was" && "$was" != "$now" && -d "$was" ]]; then
        echo "$was" >"$UB_STATE/dumps-previous"
        hint_as dumps_move "The next run moves the dumps from $was to $now" from "$was" to "$now"
    fi
    ok_as settings_written "settings.ini written ($UB_SETTINGS)" path "$UB_SETTINGS"
    [[ -f "$UB_STATE/settings.ini.$TS" ]] && hint_as settings_previous "Previous version: state/settings.ini.$TS" file "state/settings.ini.$TS"
    return 0
}

# 2.67: Kopia didn't answer a call within its limit (kopia_silent, lib/common.sh): said once, as an error - the policies
# this Apply wanted are not set; the rest of the Apply (settings.ini) stays as it is, the next Apply tries again
KOPIA_SILENT_SAID="no"
kopia_silent_say() {
    [[ "$KOPIA_SILENT_SAID" == "yes" ]] && return 0
    KOPIA_SILENT_SAID="yes"
    local s; s="$(kopia_silent_seconds)"
    bad_as kopia_silent "Kopia did not answer within ${s:-?} s - its policies are not set; the next Apply tries again" seconds "${s:-?}"
}

apply_kopia_policies() {
    if [[ "$KOPIA_POLICY_READY" != "yes" ]]; then
        if kopia_silent; then kopia_silent_say; else hint_as policies_not_set "Kopia policies not set (Kopia check incomplete)"; fi
        return 0
    fi
    load_settings >/dev/null
    plan_build
    new_local_state_load; new_local_scan_live      # folders still new stay left out (2.21)
    kopia_mounts_load; kopia_status_load || { kopia_silent && kopia_silent_say; return 1; }; kopia_policies_load
    kopia_silent && { kopia_silent_say; return 0; }  # its policies not read: nothing compared, nothing set
    local kind hpath share cpath changes=0 KP_APPLY=yes     # KP_APPLY: lib/common.sh kopia_above_ignores
    local -a todo=()
    sub "Kopia policies (wanted, from settings.ini)"
    while IFS='|' read -r kind hpath share; do
        [[ -z "$kind" ]] && continue
        cpath="$(k_path "$hpath")" || { wrn_as policy_unmapped "$hpath is not mapped into the container" path "$hpath"; continue; }
        if kopia_policy_eval "$cpath" "$kind" "$(kopia_want_ignores "$kind" "$share")" "$(kopia_want_retention "$kind" "$share")" "$(kopia_never_tol "$kind")"; then
            ok_as policy_ok "$cpath" path "$cpath"
        else
            say "  ${C_Y}change${C_0} $cpath"; printf '%s' "$KP_DIFF" | while IFS= read -r l; do say "    $l"; done
            todo+=( "$cpath" ); changes=$((changes+1))
            KPA["$cpath"]="$(printf '%q ' "${KP_ARGS[@]}")"
        fi
    done < <(kopia_targets)
    (( changes == 0 )) && { ok_as policies_match "All policies match"; return 0; }
    [[ "$MODE" == "check" ]] && return 0
    ask_yn "  Write $changes policy change(s) to Kopia?" y || { wrn_as policies_not_written "Policies not written - backup.sh will report it"; return 0; }
    for cpath in "${todo[@]}"; do
        eval "local -a args=( ${KPA[$cpath]} )"
        # shellcheck disable=SC2154
        if kopia_x policy set "$KOPIA_ID:$cpath" "${args[@]}" >>"$LOG_FILE" 2>&1; then ok_as policy_set "set: $cpath" path "$cpath"
        elif kopia_silent; then kopia_silent_say; break      # 2.67: the changes after it not tried (each would wait as long)
        else bad_as policy_set_failed "policy set $cpath failed (see $LOG_FILE)" path "$cpath"; fi
    done
}
declare -A KPA=()
declare -a KOPIA_SOURCES=()   # "state<US>source" - active foreign orphan own gone; an orphan also "<US>kind<US>name<US>why<US>snapshots<US>newest<US>bytes<US>files",
                              # an active one too (2.87.4; why and snapshots empty)
SOURCES_UNITS="no"; SOURCES_COUNTED=0

# sources_old_unit <path> <source>  -> "kind<US>name<US>why<US>snapshots<US>newest<US>bytes<US>files" of an old source under the
# mount root (2.59, for the page's words): kind share|app|vm|flash and its name when the path is in exactly the office's shape
# (else kind empty, why other); why gone | not_offsite (the unit is there - it just no longer goes to Kopia) | unknown (Docker,
# libvirt or Unraid's share list couldn't be asked); its snapshots and the newest one's start (the first 30 such sources
# counted; else 0 and empty); 2.87.4 (the move page) the size and files of its newest complete snapshot - what came back on a
# new server can be held against it («not back yet?») - empty when not counted or none is complete; since 2.87.6 the start
# too is the newest complete one's
sources_old_unit() {
    local p="$1" src="$2" u kind="" name="" there why="other" n=0 t="" b="" f="" js e=()
    if [[ "$SOURCES_UNITS" != "yes" ]]; then
        SOURCES_UNITS="yes"; ORPH_ROOT="$(k_path "$MOUNT_ROOT")" || ORPH_ROOT=""
        orphans_units_load
    fi
    if u="$(orphans_unit "$p")"; then
        IFS=$'\t' read -r kind name there <<<"$u"
        case "$there" in no) why="gone" ;; yes) why="not_offsite" ;; *) why="unknown" ;; esac
    fi
    if (( SOURCES_COUNTED < 30 )); then
        SOURCES_COUNTED=$((SOURCES_COUNTED + 1))
        [[ "$KOPIA_RUN_UID" != "0" ]] && e=( -e HOME=/tmp )
        js="$(timeout "${UB_KOPIA_LIST_TIMEOUT:-60}" docker exec -u "$KOPIA_RUN_UID" "${e[@]}" "${KOPIA_ENV_ARGS[@]}" "$KOPIA_CONTAINER" \
                  kopia --no-progress "${KOPIA_CFG_ARGS[@]}" snapshot list "$src" --json 2>>"$LOG_FILE")"
        if jq -e 'type == "array"' >/dev/null 2>&1 <<<"$js"; then
            # (the size as --orphans counts it: Kopia's stats, else the root's summary; - when none is complete)
            IFS=$'\x1f' read -r n t b f <<<"$(jq -r --arg p "$p" --arg u "$KOPIA_USER" --arg h "$KOPIA_HOST" "$KOPIA_JQ"'[.[]? | select(.source.path == $p
                and .source.userName == $u and .source.host == $h)]
                | ((map(select(whole)) | max_by(.startTime // "")) // null) as $c
                | def num: if type == "number" and . >= 0 then floor | tostring else "-" end;
                  [length, ($c.startTime // ""),
                   (if $c == null then "-" else ($c.stats.totalSize // $c.rootEntry.summ.size) | num end),
                   (if $c == null then "-" else ($c.rootEntry.summ.files // $c.stats.fileCount) | num end)] | map(tostring) | join("\u001f")' <<<"$js" 2>/dev/null)"
            [[ "$n" =~ ^[0-9]+$ ]] || { n=0; t=""; }
            [[ "$b" =~ ^[0-9]+$ ]] || b=""
            [[ "$f" =~ ^[0-9]+$ ]] || f=""
        fi
    fi
    printf '%s\x1f%s\x1f%s\x1f%s\x1f%s\x1f%s\x1f%s' "$kind" "$name" "$why" "$n" "$t" "$b" "$f"
}
DECIDE_RETIRE="no"

# Old and orphaned sources
step_kopia_sources() {
    [[ "$KOPIA_POLICY_READY" == "yes" ]] || return 0
    kopia_silent && return 0          # 2.67: Kopia didn't answer before (said once: kopia_silent) - not asked again
    sub "Sources in the repository"
    local src u h p want_paths="" kind hpath share cpath
    while IFS='|' read -r kind hpath share; do
        [[ "$kind" == "root" || -z "$kind" ]] && continue
        cpath="$(k_path "$hpath")" && want_paths+="$cpath"$'\n'
    done < <(kopia_targets; parts_targets | while IFS= read -r share; do printf 'share|%s|%s\n' "$(share_kopia_hostpath "$share")" "$share"; done)   # 2.87: the held ones too
    local croot; croot="$(k_path "$MOUNT_ROOT")"
    local -a retire=()
    local js list; js="$(kopia_sources_json)"; list="$(kopia_sources <<<"$js")"
    # 2.87.4: the Container Path of this identity's sources so far (the plan's old_root; the page holds the mapping against it)
    KOPIA_OLD_ROOT="$(kopia_old_root <<<"$js")"; KOPIA_OLD_ROOT_LOADED="yes"
    # 2.87.4: what an active source is and its newest copy: one an older server made is said on the page before it goes on
    local -A last=(); local n t b f
    while IFS=$'\x1f' read -r p t b f; do [[ -n "$p" ]] && last[$p]="$t"$'\x1f'"$b"$'\x1f'"$f"; done < <(kopia_sources_newest <<<"$js")
    ORPH_ROOT="$croot"
    KOPIA_SOURCES=()
    while IFS= read -r src; do
        [[ -z "$src" ]] && continue
        u="${src%%@*}"; h="${src#*@}"; h="${h%%:*}"; p="${src#*:}"
        if [[ "$u@$h" != "$KOPIA_ID" ]]; then hint_as source_foreign "foreign   $src (another identity)" source "$src"; KOPIA_SOURCES+=( "foreign"$'\x1f'"$src" ); continue; fi
        if grep -Fxq -- "$p" <<<"$want_paths"; then
            ok_as source_active "active    $p" path "$p"
            kind=""; n=""; IFS=$'\t' read -r kind n t <<<"$(orphans_unit "$p")"
            KOPIA_SOURCES+=( "active"$'\x1f'"$src"$'\x1f'"$kind"$'\x1f'"$n"$'\x1f\x1f\x1f'"${last[$p]:-}" ); continue
        fi
        if [[ "$p" == "$croot" || "$p" == "$croot/"* ]]; then
            wrn_as source_orphan "orphaned  $p (under $croot, but no longer a share)" path "$p" source "$src"; retire+=( "$src" )
            KOPIA_SOURCES+=( "orphan"$'\x1f'"$src"$'\x1f'"$(sources_old_unit "$p" "$src")" ); continue
        fi
        if docker exec "$KOPIA_CONTAINER" test -e "$p" 2>/dev/null; then
            hint_as source_own "your own $p (not managed by $UB_NAME - needs its own mapping)" path "$p" source "$src"
            KOPIA_SOURCES+=( "own"$'\x1f'"$src" )
        else
            KOPIA_SOURCES+=( "gone"$'\x1f'"$src" )
            wrn_as source_gone "no path $p - no longer exists inside the container (e.g. from an earlier backup script)." path "$p" source "$src"
            hint_as more "          If that was a backup of your own with a schedule in the KopiaUI, its mapping is missing -"
            hint_as more "          add it again or take the share in here with mode=kopia."
            retire+=( "$src" )
        fi
    done <<<"$list"

    [[ "$MODE" == "check" || "$MODE" == "plan" ]] && return 0
    [[ ${#retire[@]} -eq 0 ]] && return 0
    # --apply: only when expressly wanted (_retire_sources = yes)
    [[ "$MODE" == "apply" && "$DECIDE_RETIRE" != "yes" ]] && return 0
    local -a tomanual=()
    for src in "${retire[@]}"; do
        u="${src%%@*}"; h="${src#*@}"; h="${h%%:*}"; p="${src#*:}"
        if [[ "$(jq -r --arg p "$p" --arg u "$u" --arg h "$h" \
                 'first(.[] | select(.target.path==$p and .target.userName==$u and .target.host==$h) | .scheduling.manual) // false' \
                 <<<"$KP_JSON")" == "true" ]]; then
            hint_as source_manual_already "          $p is already set to manual" path "$p"
        else
            tomanual+=( "$src" )
        fi
    done
    if [[ ${#tomanual[@]} -gt 0 ]] && \
       ask_yn "  Set ${#tomanual[@]} old/orphaned source(s) to 'manual' (Kopia no longer schedules them, the snapshots stay)?" y; then
        for src in "${tomanual[@]}"; do
            if kopia_x policy set "$src" --manual >>"$LOG_FILE" 2>&1; then ok_as source_manual "manual: $src" source "$src"
            elif kopia_silent; then kopia_silent_say; return 0
            else wrn_as source_manual_failed "could not switch $src" source "$src"; fi
        done
    fi
    interactive || return 0
    say "  Deleting removes ALL snapshots of a source for good (the space is freed at the next"
    say "  Kopia maintenance). Do it only once the new run has succeeded."
    for src in "${retire[@]}"; do
        ask "  Delete '$src'? To delete, type DELETE" "no"
        if [[ "$REPLY" == "DELETE" ]]; then
            kopia_x snapshot delete --all-snapshots-for-source "$src" --delete >>"$LOG_FILE" 2>&1 \
                && ok_as source_deleted "deleted: $src" source "$src" || bad_as source_delete_failed "Deleting $src failed" source "$src"
        fi
    done
}



##############################################################################
# Step 8: User Scripts, cleaning up, finishing
##############################################################################
step_finish() {
    hdr "Schedule and cleaning up"
    explain <<'TXT'
Installed as a plugin, the office keeps the nightly run in its own cron file and you
set the time at Mr. Backupsy's desk. Otherwise User Scripts needs its script under
/boot/config/plugins/user.scripts/scripts/. Only a call of backup.sh in the script folder
lies there (#arrayStarted=true: runs only with the array started). You set the schedule
in the web interface (Custom, e.g. 0 3 * * *).
TXT
    local us_root="$UB_BOOT/config/plugins/user.scripts/scripts"
    local us_dir="$us_root/$UB_USER_SCRIPT" upath
    upath="$(ub_user_path)"
    if ub_is_plugin; then
        # the plugin keeps the schedule in its own cron file; the office sets it
        hint_as schedule_at_desk "Set the time at Mr. Backupsy's desk in the office: Schedule..."
    elif [[ -d "$us_root" ]]; then
        # the old name: normally the office has moved it already (with its schedule)
        if [[ -d "$us_root/$UB_NAME" && ! -e "$us_dir" ]]; then
            mv "$us_root/$UB_NAME" "$us_dir" && echo "$UB_USER_SCRIPT" >"$us_dir/name" \
                && hint_as user_script_renamed "User Script '$UB_NAME' is now called '$UB_USER_SCRIPT' - check the schedule there" old "$UB_NAME" new "$UB_USER_SCRIPT"
        fi
        if [[ -f "$us_dir/script" ]] && grep -q "$upath/backup.sh" "$us_dir/script"; then
            ok_as user_script_present "User Script '$UB_USER_SCRIPT' present" name "$UB_USER_SCRIPT"
        elif ask_yn "  Create the User Script '$UB_USER_SCRIPT'? (only a 3-line call on the flash, everything else stays in $upath)" y; then
            mkdir -p "$us_dir"
            cat >"$us_dir/script" <<EOF
#!/bin/bash
#description=Unraid Secretary Office - Mr. Backupsy's nightly backup: snapshots, database dumps, Kopia offsite. Set up and scheduled in the office. Code: $upath, data: $(dirname "$upath")/data/$UB_NAME
#arrayStarted=true
exec "$upath/backup.sh" "\$@"
EOF
            echo "$UB_USER_SCRIPT" >"$us_dir/name"
            ok_as user_script_created "Created: $us_dir/script" name "$UB_USER_SCRIPT"
        fi
        hint_as user_script_schedule "Set the schedule in Settings > User Scripts: Custom, e.g. 0 3 * * *"
    fi
}

# Other User Scripts that start a backup too (2.66: also in a plan - up to 2.65 only an apply looked, and a script that
# starts this engine's backup.sh, e.g. the old «unraid-backup» from before the office, was never named): one that runs
# this engine (its folder unraid-backup / the setup's own name, or a call of backup.sh in an unraid-backup folder or in
# this script folder) on a schedule of its own makes a second backup - said with its schedule; one without a schedule
# only as a hint. One that makes snapshots or Kopia runs of its own as before. Never changed, never switched off.
user_scripts_other() {
    local us_root="$UB_BOOT/config/plugins/user.scripts/scripts" f name sched="" freq custom line
    for f in "$us_root"/*/script; do
        [[ -f "$f" && ! -L "$f" ]] || continue
        name="$(basename "$(dirname "$f")")"
        # without the plugin the setup's own entry (and its old name, which step_finish renames) is the schedule; under
        # the plugin the office's cron file runs the backup: every script is another
        ub_is_plugin || [[ "$name" != "$UB_USER_SCRIPT" && "$name" != "$UB_NAME" ]] || continue
        if [[ "$name" == "$UB_NAME" || "$name" == "$UB_USER_SCRIPT" ]] || grep -qE 'unraid-backup/backup\.sh' "$f" 2>/dev/null \
            || grep -qF -- "$UB_DIR/backup.sh" "$f" 2>/dev/null; then
            line="$(jq -r --arg k "$f" '.[$k] // {} | [(.frequency // ""), (.custom // "")] | join("\u001f")' \
                "$UB_BOOT/config/plugins/user.scripts/schedule.json" 2>/dev/null)" || line=""
            freq="${line%%$'\x1f'*}"; custom="${line#*$'\x1f'}"
            case "$freq" in
                ""|disabled) hint_as user_script_old_idle "User Script '$name' starts a backup with this engine but has no schedule - nothing runs twice; delete it in Settings > User Scripts when you like" script "$name" ;;
                *) [[ "$freq" == custom ]] && sched="$custom" || sched="$freq"
                   wrn_as user_script_old_backup "User Script '$name' starts a backup on a schedule of its own ($sched) - two backups on two schedules. Switch its schedule off (or delete it) in Settings > User Scripts; the backup's schedule is set at Mr. Backupsy's desk" script "$name" schedule "$sched" ;;
            esac
        elif grep -qE 'kopia[^|]* snapshot create|zfs snapshot|btrfs subvolume snapshot' "$f" 2>/dev/null; then
            wrn_as user_script_snapshots "User Script '$name' also makes snapshots/Kopia runs - check whether it has been replaced (otherwise switch off its schedule there)" script "$name"
        fi
    done
    return 0
}

summary() {
    say ""
    band "Result" "== Result =="
    plan_build
    if is_yes "$KOPIA_ENABLED"; then
        say "  Shares to Kopia:      ${PLAN_KOPIA[*]:-none}"
        (( ${#PLAN_KITEMS[@]} )) && say "  Own Kopia sources:    $(for it in "${PLAN_KITEMS[@]}"; do IFS='|' read -r t n _ <<<"$it"; printf '%s:%s ' "$t" "$n"; done)"
    else say "  Kopia:                off (local snapshots and dumps only)"; fi
    say "  Local only (snapshot): $(for s in "${PLAN_SNAP[@]}"; do in_list "$s" "${PLAN_KOPIA[@]}" || printf '%s ' "$s"; done)"
    say "  ZFS datasets:         ${#PLAN_ZFS[@]}   btrfs bases: ${#PLAN_BTRFS[@]}   flash: $PLAN_FLASH"
    say "  Errors: $ERRORS   warnings: $WARNINGS   log: $LOG_FILE"
    say ""
    say "  Next steps:"
    say "    1. Dry run:       UB_DRY_RUN=1 $(ub_user_path)/backup.sh"
    if ub_is_plugin; then
        say "    2. First run:     at Mr. Backupsy's desk in the office, or wait for the schedule"
    else
        say "    2. First run:     'Run in Background' in User Scripts, or wait for the schedule"
    fi
    say "    3. Check:         $UB_LOGS/latest.log  (or at Mr. Backupsy's desk in the office)"
}

##############################################################################
# Check mode
##############################################################################
run_check() {
    hdr "Check against settings.ini"
    load_settings || { bad "settings.ini is missing - run setup.sh without --check first"; return 1; }
    setup_targets                        # 2.93: the plan and the drift ask for every target (copies_any), as a run does
    inv_scan; parts_zfs_whole; docker_load; vm_load; parts_look; plan_build
    drift_check_settings
    drift_check_shares
    drift_check_containers
    drift_check_vms
    unheld_scan
    drift_check_items
    drift_check_new_local
    drift_check_kopia
    parts_say; unheld_say
    if [[ ${#DRIFT[@]} -eq 0 ]]; then ok "No drift"
    else drift_text | while IFS= read -r l; do say "  $l"; done; fi
    if [[ "$KOPIA_OK" == "yes" ]]; then
        kopia_probe_propagation && ok "Live test of the mount propagation into '$KOPIA_CONTAINER' passed" \
                                || bad "Live test: '$KOPIA_CONTAINER' does not see new mounts under $MOUNT_ROOT"
    fi
    say ""
    say "  Plan: ${#PLAN_KOPIA[@]} shares to Kopia, ${#PLAN_ZFS[@]} ZFS datasets, ${#PLAN_BTRFS[@]} btrfs bases, flash $PLAN_FLASH"
}

##############################################################################
# For user interfaces: plan, decisions, status (--plan / --apply)
##############################################################################
# Everything with fixed English keys (interface UB_INTERFACE as with
# backup.sh). Texts in "text"/"why_text" are for people only; whoever
# translates takes the codes.
SETUP_STARTED=0
WRITTEN="no"

# Lines "a<US>b<US>c" -> JSON array of objects with the field names $*
us_json() { jq -Rn --arg f "$*" '($f | split(" ")) as $k
    | [inputs | split("\u001f") as $v | [range(0; $k | length) | {key: $k[.], value: ($v[.] // "")}] | from_entries]'; }

setup_status_write() { # setup_status_write <result>
    local tmp="$UB_STATE/.setup-status.json.$$"
    if msgs_json | jq -c \
        --arg mode "$MODE" --arg result "$1" --arg version "$UB_VERSION" --argjson interface "$UB_INTERFACE" \
        --argjson pid "$$" --argjson started "$SETUP_STARTED" --argjson now "$(date +%s)" \
        --arg written "$WRITTEN" --argjson errors "$ERRORS" --argjson warnings "$WARNINGS" --arg log "$(basename "$LOG_FILE")" \
        '{interface: $interface, version: $version, mode: $mode, pid: $pid, started: $started, updated: $now,
          finished: (if $result == "running" then 0 else $now end), result: $result, written: ($written == "yes"),
          errors: $errors, warnings: $warnings, log: $log, messages: map(select(.text != ""))}' >"$tmp" 2>/dev/null; then
        mv -f "$tmp" "$UB_STATE/setup-status.json"
    else
        rm -f "$tmp"
    fi
}

# Start anew: what the setup decided goes aside (state/reset-<time>/), so the
# next plan proposes everything as on a new server. Nothing backed up is touched;
# without settings.ini backup.sh refuses to run until the next apply.
step_forget() {
    local dir="$UB_STATE/reset-$TS" f n=0
    [[ -e "$dir" ]] && dir="$dir-$$"
    if [[ ! -e "$UB_SETTINGS" && ! -e "$UB_STATE/setup-decisions.json" && ! -e "$UB_STATE/setup-plan.json" ]]; then
        ok_as forget_nothing "Nothing to forget - there are no settings yet"; return 0
    fi
    if interactive && ! ask_yn "Forget the settings and start the setup anew (backups stop until you apply again)?" n; then
        say "Nothing changed."; return 0
    fi
    mkdir -m 700 -p "$dir" || { bad_as forget_dir_failed "Cannot create $dir" dir "$dir"; return 1; }
    # the [partner] sections are the Team Lead's agreement, not the setup's: they stay for the next setup (2.27)
    if [[ -f "$UB_SETTINGS" ]] && grep -q '^\[partner "' "$UB_SETTINGS"; then
        awk '/^\[/ { keep = ($0 ~ /^\[partner "[0-9a-f]{8}"\]$/) } keep' "$UB_SETTINGS" >"$UB_STATE/.partners-kept.ini.$$" \
            && chmod 600 "$UB_STATE/.partners-kept.ini.$$" && mv -f "$UB_STATE/.partners-kept.ini.$$" "$UB_STATE/partners-kept.ini" \
            && hint_as partners_kept "The partner offices stay (state/partners-kept.ini) - the next setup takes them up again; only the units ticked for them start anew"
        rm -f "$UB_STATE/.partners-kept.ini.$$"
    fi
    for f in "$UB_SETTINGS" "$UB_STATE/setup-decisions.json" "$UB_STATE/setup-plan.json"; do
        [[ -e "$f" ]] || continue
        mv -f "$f" "$dir/" || { bad_as forget_move_failed "Cannot move $f to $dir" file "$f" dir "$dir"; return 1; }
        n=$((n+1))
    done
    ok_as forget_done "$n file(s) put aside in $dir - the next setup starts as on a new server" n "$n" dir "$dir"
    hint_as forget_backups_stop "Back up again only after the next apply; snapshots, dumps and Kopia stay as they are"
    [[ -e "$dir/settings.ini" ]] && hint_as forget_undo "To go back: mv $dir/settings.ini $UB_SETTINGS" file "$dir/settings.ini" to "$UB_SETTINGS"
    return 0
}

# 2.67: an Apply that wrote settings.ini but met an error afterwards (a Kopia policy not set, Kopia not answering) ends
# with the result «errors» - up to 2.66 «ok», and the office said «Applied»
setup_end() {
    local rc=$?
    if (( rc != 0 )); then setup_status_write failed
    elif [[ "$MODE" == "apply" && "$WRITTEN" == "yes" ]] && (( ERRORS > 0 )); then setup_status_write errors
    else setup_status_write ok; fi
    ub_holder_clear
}

# Lay decisions (JSON object key -> value or list) over the values so far:
# they become the defaults, the rest runs like --yes.
# Dumps and Nextclouds apply only if they are in the decisions.
decisions_load() {
    local f="${UB_DECISIONS:-}" k v sec n=0
    [[ -n "$f" && -r "$f" ]] || { bad_as decisions_missing "Decisions are missing: ${f:-?}" file "${f:-?}"; exit 1; }
    jq -e 'type == "object"' "$f" >/dev/null 2>&1 || { bad_as decisions_bad "The decisions are not a JSON object: $f" file "$f"; exit 1; }
    # what went offsite so far, before the decisions lie over it (share_went_out)
    WAS_MAIN="$(old "kopia|enabled" yes)"
    for k in "${!OLD[@]}"; do [[ "$k" == share\|*\|mode && "${OLD[$k]}" == "kopia" ]] && { sec="${k#share|}"; WAS_OUT[${sec%|mode}]=1; }; done
    # dumps, Nextclouds, apps and the VMs' own Kopia sources count only when they are in the decisions
    for k in "${!OLD[@]}"; do
        [[ "$k" == dump\|* || "$k" == nextcloud\|* || "$k" == app\|* || "$k" =~ ^vm\|.+\|(kopia|folder|kopia_retention|kopia_ignore)$ ]] && unset 'OLD[$k]'
    done
    local -a keep=(); for sec in "${OLD_SECTIONS[@]}"; do [[ "$sec" == dump\|* || "$sec" == nextcloud\|* || "$sec" == app\|* ]] || keep+=( "$sec" ); done
    OLD_SECTIONS=( "${keep[@]}" )
    while IFS= read -r -d '' k && IFS= read -r -d '' v; do
        if [[ "$k" == "_retire_sources" ]]; then DECIDE_RETIRE="$v"; continue; fi
        if [[ ! "$k" =~ ^[a-z_]+(\|[^|]+)?\|[a-z_]+$ || "$v" == *$'\n'* ]]; then wrn_as decision_invalid "Decision '$k' ignored (invalid)" key "$k"; continue; fi
        OLD[$k]="${v//$'\x1f'/$'\n'}"
        sec="${k%|*}"; old_has "$sec" || OLD_SECTIONS+=( "$sec" )
        n=$((n+1))
    done < <(jq --raw-output0 'to_entries[] | .key, (if (.value | type) == "array" then (.value | map(tostring) | join("\u001f")) else (.value | tostring) end)' "$f")
    ok_as decisions_taken "$n decisions taken over from the office" n "$n"
}

# The shares a container binds: "share|path in it|rw" joined by <RS> (for the office's apps step)
ct_share_binds() { # ct_share_binds <container>
    local src rw r
    while IFS='|' read -r src _ rw; do
        [[ -z "$src" ]] && continue
        r="$(path_share "$src")" || continue
        [[ "${r%%|*}" == "*" ]] && continue
        printf '%s|%s\x1e' "$r" "$rw"
    done <<<"${CT_BINDS[$1]:-}"
}

# Kopia rules the office offers per app (never set unasked): folders that are rebuilt by the app itself -
# caches, transcodes, logs, updates, and Immich's thumbnails and re-encoded videos (rebuilding those takes
# hours). Paths inside the container; only what exists (on awake disks) and lies in a share is offered.
offer_candidates() { # offer_candidates <container>  -> lines "kind|path inside the container"
    local c="$1" P="/config/Library/Application Support/Plex Media Server" x
    case "$(media_kind "${CT_IMAGE[$c]}")" in
        emby)     printf '%s\n' "cache|/config/cache" "transcode|/config/transcoding-temp" "log|/config/logs" ;;
        jellyfin) printf '%s\n' "cache|/config/cache" "cache|/cache" "transcode|/config/transcodes" "transcode|/config/data/transcodes" \
                                 "transcode|/cache/transcodes" "log|/config/log" ;;
        plex)     printf '%s\n' "cache|$P/Cache" "codec|$P/Codecs" "crash|$P/Crash Reports" "log|$P/Logs" "update|$P/Updates" "transcode|/transcode" ;;
    esac
    if is_immich_server "${CT_IMAGE[$c]}"; then
        for x in /data /usr/src/app/upload; do printf '%s\n' "thumbs|$x/thumbs" "video|$x/encoded-video"; done
    fi
    return 0
}
# container_offers <container>  -> "share|path in the share|kind" joined by <RS>; a folder below one already offered is left out
container_offers() {
    local c="$1" k p hp where r e out="" below
    local -a seen=()
    while IFS='|' read -r k p; do
        [[ -z "$k" ]] && continue
        hp="$(ct_host_path "$c" "$p")" || continue
        r="$(path_share "$hp")" || continue
        [[ "${r%%|*}" == "*" || -z "${r#*|}" ]] && continue
        below=0; for e in "${seen[@]}"; do [[ "$r/" == "$e/"* ]] && below=1; done
        (( below )) && continue
        where="$(ub_path_where "$hp")"; [[ -n "$where" && -d "$where" ]] || continue
        seen+=( "$r" )
        out+="$r|$k"$'\x1e'
    done < <(offer_candidates "$c")
    printf '%s' "$out"
}
# container_data <container>  -> "kind|share|path in the share" for Nextcloud's and Immich's files (empty otherwise)
container_data() {
    local c="$1" hp="" r x kind=""
    if [[ -n "${NC_DATA[$c]:-}" ]]; then kind="nextcloud"; hp="$(ct_host_path "$c" "${NC_DATA[$c]}")" || hp=""
    elif is_immich_server "${CT_IMAGE[$c]}"; then
        kind="immich"
        for x in /data /usr/src/app/upload; do hp="$(ct_host_path "$c" "$x")" && break; done
    fi
    [[ -n "$hp" ]] || return 0
    r="$(path_share "$hp")" || return 0
    [[ "${r%%|*}" == "*" ]] && return 0
    printf '%s|%s' "$kind" "$r"
}

# 2.99.9: container_dbdir <container>  -> "share/folder" when an app folder IS its database's data folder (the official MariaDB,
# MySQL and Postgres images' paths, as backup.sh app_db_datadir knows them): the engine writes no package in there, so a
# partner that gets the share gets the bare data, neither dump nor template
container_dbdir() {
    local x hp r
    for x in /var/lib/mysql /var/lib/mariadb /var/lib/postgresql/data; do
        hp="$(ct_host_path "$1" "$x")" && r="$(path_share "$hp")" || continue
        [[ "${r%%|*}" == "*" || -z "${r#*|}" || "${r#*|}" == */* ]] && continue
        printf '%s/%s' "${r%%|*}" "${r#*|}"; return 0
    done
}

# key<US>value lines -> JSON object; lists (ignore, no_stop, ...) as arrays
plan_kv() {
    jq -Rn '[inputs | select(length > 0) | index("\u001f") as $i | {key: .[0:$i], value: .[$i + 1:]}]
            | map(if (.key | test("\\|(ignore|no_stop|known|skip|kopia_ignore|kopia_known|exclude_dataset|tar_exclude|folder|partner|partner_place)$"))
                  then .value |= (split("\u001e") | map(select(length > 0))) else . end) | from_entries'
}

# Everything a user interface needs to decide -> state/setup-plan.json
plan_write() {
    local k s n b tmp="$UB_STATE/.setup-plan.json.$$"
    local p shares cts dbs miss ncs bases srcs maps
    p="$(for k in "${!P[@]}"; do printf '%s\x1f%s\n' "$k" "${P[$k]//$'\n'/$'\x1e'}"; done | plan_kv)"
    # what settings.ini says today, in the same form - so a page can show what Apply really changes
    local o="{}"
    [[ "$HAVE_SETTINGS" == "yes" ]] && o="$(for k in "${!OLD[@]}"; do printf '%s\x1f%s\n' "$k" "${OLD[$k]//$'\n'/$'\x1e'}"; done | plan_kv)"
    local pending="[]"
    [[ "$HAVE_SETTINGS" == "yes" ]] && pending="$(settings_pending)"
    local syslog_sh=""
    local -A logical=()                              # 2.87.4: the share's files uncompressed, as Kopia counts them
    while IFS='|' read -r s n; do [[ -n "$s" ]] && logical[$s]="$n"; done < <(inv_logical)
    syslog_sh="$(syslog_share)" || syslog_sh=""      # 2.32: the share Unraid's syslog server writes into, flagged in every plan
    shares="$(for s in "${SH[@]}"; do
        local kids="" sug=""
        while IFS='|' read -r b n _; do [[ -n "$n" ]] && kids+="$n"$'\x1e'; done <<<"${INV_CHILDREN[$s]:-}"
        sug="$(appdata_suggestions "$s" | tr '\n' $'\x1e')"
        printf '%s\x1f' "$s" "$(pget "share|$s|mode")" "${WHY_CODE[$s]:-}" "${WHY_ARG[$s]:-}" "${WHY[$s]:-}" \
            "$(inv_locnames "$s" 2>/dev/null)" "$(inv_locnames_short "$s" 2>/dev/null)" "${INV_METHOD[$s]:-}" "${INV_LAYOUT[$s]:-}" \
            "${SH_GB[$s]:-}" "$(printf '%s' "${INV_NOTE[$s]:-}" | tr '\n' $'\x1e')" "$(inv_has_share "$s" && echo 1)" "$kids" "$sug" \
            "$([[ -n "$syslog_sh" && "$s" == "$syslog_sh" ]] && echo 1)" "${SH_BYTES[$s]:-}" "${logical[$s]:-${SH_BYTES[$s]:-}}"
        echo
    done | us_json name mode why why_arg why_text locations where method layout gb notes exists children folders syslog bytes logical \
         | jq 'map(.exists = (.exists == "1") | .syslog = (.syslog == "1") | .gb = (if .gb == "" then null else (.gb | tonumber) end)
                   | .bytes = (if .bytes == "" then null else (.bytes | tonumber) end) | .logical = (if .logical == "" then null else (.logical | tonumber) end)
                   | .notes = (.notes | split("\u001e") | map(select(length > 0)))
                   | .children = (.children | split("\u001e") | map(select(length > 0)))
                   | .folders = (.folders | split("\u001e") | map(select(length > 0) | split("|") | {dir: .[0], container: .[1]})))')"
    # the new folders of each share going to Kopia: waiting for a decision, only local so far (2.21); (2.37) per share
    # app_share: ["docker"] / ["vm"] when Unraid names it as the place for app configs / VMs (only there new folders
    # can wait - in every other share they go with the share), else null
    ub_app_shares_load
    shares="$(jq -c --argjson w "$(new_local_json)" --argjson a "$(for s in "${!APP_SHARE[@]}"; do printf '%s\x1f%s\n' "$s" "${APP_SHARE[$s]}"; done \
                | jq -Rn '[inputs | select(length > 0) | split("\u001f") | {key: .[0], value: (.[1] | split(" "))}] | from_entries')" 'map(.name as $n
        | .waiting = [$w[] | select(.share == $n) | {dir: .folder, bytes, first_seen: (if .first_seen > 0 then .first_seen else null end)}]
        | .app_share = ($a[$n] // null))' <<<"$shares")" \
        || shares="[]"
    cts="$(for n in "${CT_NAMES[@]}"; do
        printf '%s\x1f' "$n" "${CT_IMAGE[$n]}" "${CT_RUNNING[$n]}" "${CT_STOP[$n]:-}" "${CT_CODE[$n]:-}" "${CT_ARG[$n]:-}" \
            "${CT_PREV[$n]:-}" "${CT_RISK[$n]:-}" "$(printf '%s' "${CT_VOLUMES[$n]:-}" | cut -d'|' -f2 | tr '\n' $'\x1e')" \
            "${CT_PROJECT[$n]:-}" "${CT_SERVICE[$n]:-}" "$([[ "$n" == "$KOPIA_CONTAINER" ]] && echo 1)" "$(ct_share_binds "$n")" \
            "$(media_kind "${CT_IMAGE[$n]}")" "$(container_offers "$n")" "$(container_data "$n")" "$(container_dbdir "$n")"
        echo
    done | us_json name image running stop why why_arg previous risk volumes project service kopia binds media offers data db_dir \
         | jq 'map(.running = (.running == "true") | .stop = (.stop == "yes") | .previous = (.previous == "1")
                   | .risk = (.risk == "1") | .kopia = (.kopia == "1")
                   | .volumes = (.volumes | split("\u001e") | map(select(length > 0)))
                   | .binds = (.binds | split("\u001e") | map(select(length > 0) | split("|") | {share: .[0], path: .[1], rw: (.[2] == "true")}))
                   | .offers = (.offers | split("\u001e") | map(select(length > 0) | split("|") | {share: .[0], path: .[1], kind: .[2]}))
                   | .db_dir = (if (.db_dir // "") == "" then null else .db_dir end)
                   | .data = (if .data == "" then null else (.data | split("|") | {kind: .[0], share: .[1], path: .[2]}) end))')"
    local vms
    vms="$(for n in "${VM_NAMES[@]}"; do
        printf '%s\x1f' "$n" "${VM_STATE[$n]:-}" "${VM_AUTOSTART[$n]:-}" "${VM_AGENT[$n]:-}" "${VM_HOSTDEV[$n]:-0}" "${VM_TPM[$n]:-}" \
            "${VM_SNAP[$n]:-}" "$(printf '%s' "${VM_OWN_DS[$n]:-}" | tr '\n' $'\x1e')" "$(printf '%s' "${VM_DISKS[$n]:-}" | tr '\n' $'\x1e')" \
            "${VM_WHY[$n]:-}" "$(vm_share_mode "$n")" "$(old_has "vm|$n" && echo 1)" "${VM_BYTES[$n]:-}" "${VM_APPARENT[$n]:-}" "$(vm_unheld "$n" && echo 1)"
        echo
    done | us_json name state autostart agent hostdev tpm snap own disks why share_mode previous bytes apparent unheld \
         | jq 'map(select(.name != "") | .hostdev = ((.hostdev // "0") | tonumber) | .tpm = (.tpm == "yes") | .autostart = (.autostart == "yes")
                   | .previous = (.previous == "1")
                   # since 2.86.3: a disk lies in a btrfs subvolume and is not in the backup (snap stays what the run goes by)
                   | .unheld = (.unheld == "1")
                   # since 2.26: what its disk files take (allocated) and what they are (apparent - what Kopia reads at a first upload)
                   | .bytes = (if (.bytes // "") == "" then null else (.bytes | tonumber) end)
                   | .apparent = (if (.apparent // "") == "" then null else (.apparent | tonumber) end)
                   | .own = (.own | split("\u001e") | map(select(length > 0)))
                   | .disks = (.disks | split("\u001e") | map(select(length > 0) | split("|")
                        | {target: .[0], source: .[1], base: .[2], fs: .[3], dataset: .[4], share: .[5]})))')" || vms='[]'
    # partners (2.27): who this office sends to (from the agreement, never asked over the network: reachable stays null)
    # and per unit whether it can travel - one dataset of its own (PARTNER_OKU / PARTNER_WHYU from step_partners)
    local partners pu
    partners="$(for k in "${!P[@]}"; do if [[ "$k" =~ ^partner\|([0-9a-f]{8})\|address$ ]]; then printf '%s\n' "${BASH_REMATCH[1]}"; fi; done | LC_ALL=C sort \
        | while IFS= read -r n; do
            printf '%s\x1f' "$n" "$(pget "partner|$n|name" "$n")" "$(pget "partner|$n|address")" "$(pget "partner|$n|port" 22)" \
                "$(pget "partner|$n|rate_mbit" 0)" "$([[ -f "$UB_PARTNER_DIR/$n.key" && -f "$UB_PARTNER_DIR/$n.known" ]] && echo 1)"
            echo
        done | us_json id name address port rate_mbit key \
        | jq --arg src "$PARTNER_SOURCE" 'map(select(.id != "") | .port = (.port | tonumber? // 22) | .rate_mbit = (.rate_mbit | tonumber? // 0)
                | .key = (.key == "1") | .reachable = null | .source = $src)')" || partners='[]'
    pu="$(for k in "${!PARTNER_OKU[@]}"; do printf '%s\x1f%s\x1f%s\x1f%s\n' "$k" "${PARTNER_OKU[$k]}" "${PARTNER_WHYU[$k]:-}" "$(sed '/^$/d' <<<"${PARTNER_LEFTU[$k]:-}" | tr '\n' $'\x1e')"; done \
        | us_json unit ok why left \
        | jq 'map(select(.unit != "") | {key: .unit, value: {ok: (.ok == "yes"), why: (if .why == "" then null else .why end),
              left: (.left | split("\u001e") | map(select(length > 0) | split("|") | {dataset: .[0], folder: (.[1] // "")}
                     + (if (.[2] // "") != "" then {owner: .[2]} else {} end)))}}) | from_entries')" || pu='{}'
    local plist_json
    plist_json() { plist "$1" | jq -R . | jq -sc .; }
    shares="$(jq -c --argjson pu "$pu" --arg place "$(pget "general|dumps_share")" \
        --argjson ids "$(for s in "${SH[@]}"; do printf '%s\x1f%s\n' "$s" "$(plist "share|$s|partner" | paste -sd' ')"; done | us_json name ids | jq -c 'map({key: .name, value: (.ids | split(" ") | map(select(length > 0)))}) | from_entries')" \
        'map(.name as $n | .partner = ($ids[$n] // []) | .partner_ok = ($pu["share:" + $n].ok // false)
             | .partner_why = (if ($pu["share:" + $n].ok // false) then null else ($pu["share:" + $n].why // "no_dataset") end)
             | .partner_left = ($pu["share:" + $n].left // [])
             | .place = ($n == $place))' <<<"$shares")" || shares="[]"
    vms="$(jq -c --argjson pu "$pu" \
        --argjson ids "$(for n in "${VM_NAMES[@]}"; do printf '%s\x1f%s\n' "$n" "$(plist "vm|$n|partner" | paste -sd' ')"; done | us_json name ids | jq -c 'map(select(.name != "") | {key: .name, value: (.ids | split(" ") | map(select(length > 0)))}) | from_entries')" \
        'map(.name as $n | .partner = ($ids[$n] // []) | .partner_ok = ($pu["vm:" + $n].ok // false)
             | .partner_why = (if ($pu["vm:" + $n].ok // false) then null else ($pu["vm:" + $n].why // "no_dataset") end))' <<<"${vms:-[]}")" || vms="[]"
    # what sleeps right now (2.28: disks.ini, read once - nothing woken): per share and VM its pools and disks asleep,
    # so the office can say «hazel sleeps now» beside the choice asleep_pools
    ub_asleep_load
    shares="$(jq -c --argjson a "$(for s in "${SH[@]}"; do printf '%s\x1f%s\n' "$s" "$(share_asleep_now "$s" | paste -sd' ')"; done | us_json name bases \
            | jq -c 'map(select(.name != "") | {key: .name, value: (.bases | split(" ") | map(select(length > 0)))}) | from_entries')" \
        'map(.name as $n | .asleep_bases = ($a[$n] // []) | .pool_asleep = ((.asleep_bases | length) > 0))' <<<"$shares")" || shares="[]"
    vms="$(jq -c --argjson a "$(for n in "${VM_NAMES[@]}"; do printf '%s\x1f%s\n' "$n" "$(vm_asleep_now "$n" | paste -sd' ')"; done | us_json name bases \
            | jq -c 'map(select(.name != "") | {key: .name, value: (.bases | split(" ") | map(select(length > 0)))}) | from_entries')" \
        'map(.name as $n | .asleep_bases = ($a[$n] // []) | .pool_asleep = ((.asleep_bases | length) > 0))' <<<"${vms:-[]}")" || vms="[]"
    local place_partner
    place_partner="$(jq -nc --arg share "$(pget "general|dumps_share")" --argjson ids "$(plist_json "general|partner_place")" --argjson pu "$pu" \
        '{share: $share, partner: $ids, partner_ok: ($pu.place.ok // false), partner_why: (if ($pu.place.ok // false) then null else ($pu.place.why // "no_dataset") end),
          partner_left: ($pu.place.left // [])}')" \
        || place_partner="null"
    unset -f plist_json
    dbs="$(printf '%s\n' "${DB_ROWS[@]}" | us_json container stack type detected where \
         | jq 'map(select(.container != "") | .dumpable = (.type | test("^(mariadb|postgres|mongodb)$")))')"
    miss="$(printf '%s\n' "${DB_MISSING[@]}" | us_json stack service image type | jq 'map(select(.stack != ""))')"
    ncs="$(printf '%s\n' "${NC_ROWS[@]}" | us_json members occ preexisting running \
         | jq 'map(select(.members != "") | .members = (.members | split(" ")) | .running = (.running != "false"))')"
    bases="$(for b in "${INV_BASES[@]}"; do printf '%s\x1f%s\x1f%s\n' "$b" "${INV_BASE_FS[$b]:-}" "${INV_BASE_KIND[$b]:-}"; done | us_json name fs kind)"
    # (2.87.4: bytes and files of the newest complete snapshot, only when counted; an active one too, without why and snapshots)
    srcs="$(printf '%s\n' "${KOPIA_SOURCES[@]}" | us_json state source kind name why snapshots newest bytes files \
         | jq 'map(select(.source != "") | if .state == "orphan" or (.state == "active" and .kind != "") then .snapshots = ((.snapshots | tonumber?) // 0)
                                                | .bytes = ((.bytes | tonumber?) // null) | .files = ((.files | tonumber?) // null)
                                                | with_entries(select(.value != null)) | (if .state == "active" then del(.why, .snapshots) else . end)
                                           else del(.kind, .name, .why, .snapshots, .newest, .bytes, .files) end)')"
    maps="$(for k in "${!KM_SRC[@]}"; do printf '%s\x1f' "${KM_SRC[$k]}" "${KM_DST[$k]}" "${KM_RW[$k]}" "${KM_PROP[$k]:-}" "$([[ $k -eq $KOPIA_MAIN ]] && echo 1)"; echo; done \
         | us_json source target rw propagation main | jq 'map(select(.source != "") | .rw = (.rw == "true") | .main = (.main == "1"))')"
    # the [app] sections of settings.ini (2.40): each with its keys and whether its app is gone (then Apply removes it)
    local apps ak
    apps="$(while IFS= read -r n; do
            [[ -n "$n" ]] || continue
            ak="$(for k in "${!OLD[@]}"; do if [[ "$k" == "app|$n|"* ]]; then printf '%s\x1f%s\n' "$k" "${OLD[$k]//$'\n'/$'\x1e'}"; fi; done | plan_kv)"
            [[ -n "$ak" ]] || ak='{}'
            jq -nc --arg n "$n" --arg gone "$(in_list "$n" "${APPS_GONE[@]}" && echo 1)" --argjson k "$ak" \
                '{name: $n, gone: ($gone == "1"), keys: ($k | with_entries(.key |= (split("|") | last)))}'
        done <<<"$(old_names app)" | jq -sc '.')" || apps="[]"
    [[ -n "$apps" ]] || apps="[]"
    # 2.60: every key some part of the engine knows, per section type (lib/common.sh UB_SCHEMA) - a settings.ini line not
    # among them is the user's own; one among them that Apply drops is said as what it is, never as «unknown»
    local known
    known="$(for k in "${!UB_SCHEMA[@]}"; do printf '%s\x1f%s\n' "$k" "${UB_SCHEMA[$k]}"; done \
        | jq -Rn '[inputs | select(length > 0) | split("\u001f") | {key: .[0], value: (.[1] | split(" ") | map(select(length > 0)))}] | from_entries')" \
        || known="null"
    local kc="${KOPIA_CONTAINER:-}" cands=""
    for n in "${CT_NAMES[@]}"; do is_kopia_image "${CT_IMAGE[$n]}" && cands+="$n"$'\x1e'; done
    msgs_json | jq -c \
        --argjson interface "$UB_INTERFACE" --arg version "$UB_VERSION" --argjson time "$(date +%s)" \
        --arg have "$HAVE_SETTINGS" --argjson P "$p" --argjson O "$o" --argjson pending "$pending" --argjson shares "$shares" --argjson containers "$cts" \
        --argjson databases "$dbs" --argjson missing "$miss" --argjson nextcloud "$ncs" --argjson bases "$bases" \
        --argjson vms "${vms:-[]}" --arg vm_service "$VM_SERVICE" --arg docker_service "$DOCKER_SERVICE" --argjson apps "$apps" \
        --arg flash_ds "${FLASH_DATASET:-}" --arg flash_fs "${FLASH_FS:-}" --arg size_timeout "$SIZE_TIMEOUT" \
        --arg k_enabled "$(pget "kopia|enabled" no)" --arg k_container "$kc" --arg k_cands "$cands" \
        --arg k_running "${kc:+${CT_RUNNING[$kc]:-}}" --arg k_image "${kc:+${CT_IMAGE[$kc]:-}}" --arg k_ready "$KOPIA_POLICY_READY" \
        --arg k_fail "$KOPIA_FAIL" --arg k_probe "$KOPIA_PROBE" --argjson k_maps "$maps" \
        --arg k_connected "${KOPIA_CONNECTED:-no}" --arg k_id "${KOPIA_ID:-}" --arg k_version "${KOPIA_VERSION:-}" \
        --arg k_storage "${KOPIA_STORAGE:-}" --arg k_host "${KOPIA_HOST:-}" --arg k_uid "${KOPIA_SERVER_UID:-}" \
        --argjson k_sources "$srcs" --arg k_old_root "${KOPIA_OLD_ROOT:-}" --arg mount_root "$MOUNT_ROOT" \
        --argjson partners "${partners:-[]}" --argjson place_partner "${place_partner:-null}" \
        --arg asleep_pools "$(pget "general|asleep_pools" wake)" --argjson asleep_nights "$UB_ASLEEP_NIGHTS" \
        --arg preset_new "$(pget "general|preset_new" auto)" --argjson known_keys "${known:-null}" \
        '{interface: $interface, version: $version, time: $time, have_settings: ($have == "yes"), known_keys: $known_keys,
          asleep_pools: $asleep_pools, asleep_nights: $asleep_nights, preset_new: $preset_new,
          sizes_measured: ($size_timeout != "0"), P: $P, O: $O, pending: $pending, shares: $shares, containers: $containers,
          databases: $databases, missing_databases: $missing, nextcloud: $nextcloud,
          vms: $vms, vm_service: ($vm_service == "yes"), docker_service: ($docker_service != "no"), apps: $apps, partners: $partners, place_partner: $place_partner,
          bases: $bases, flash: {dataset: $flash_ds, fs: $flash_fs}, mount_root: $mount_root,
          kopia: {enabled: ($k_enabled == "yes"), container: $k_container,
                  candidates: ($k_cands | split("\u001e") | map(select(length > 0))),
                  running: ($k_running == "true"), image: $k_image, ready: ($k_ready == "yes"),
                  problem: (if $k_fail == "" then null else $k_fail end),
                  probe: (if $k_probe == "" then null else ($k_probe | tonumber) end), mappings: $k_maps,
                  connected: ($k_connected == "yes"), identity: $k_id, version: $k_version, storage: $k_storage,
                  host_is_container_id: ($k_host | test("^[0-9a-f]{12}$")), server_uid: $k_uid, sources: $k_sources,
                  old_root: (if $k_old_root == "" then null else $k_old_root end)},
          messages: map(select(.text != ""))}' >"$tmp" \
        && mv -f "$tmp" "$UB_STATE/setup-plan.json" && ok_as plan_written "Plan written: $UB_STATE/setup-plan.json" path "$UB_STATE/setup-plan.json" \
        || { rm -f "$tmp"; bad_as plan_write_failed "The plan could not be written" path "$UB_STATE/setup-plan.json"; return 1; }
}

##############################################################################
# Old Kopia sources (2.51; 2.59 also of units still there): --orphans lists them, --orphans-delete=<file> deletes them
##############################################################################
# Only the office's own sources are ever offered: this identity's, a path exactly as the engine names them under the
# mount root in the container (<root>/<share>, <root>/.apps/<folder>, <root>/.vms/<folder>, <root>/_flash; never <root>
# itself), of a unit that is no longer there (why gone) - a share neither Unraid (shares.ini) nor settings.ini knows, an
# app without a container or Compose project of that folder name, a VM libvirt doesn't list (and none settings.ini still
# names) - or (2.59, why not_offsite) of a unit that is there but no longer at a Kopia level in settings.ini: only its
# older snapshots lie in Kopia. A unit at a Kopia level is never offered. When Docker, libvirt or Unraid's share list
# can't be asked, nothing of that kind is offered. Another identity's sources, paths of the user's own or an old
# script's are never offered, never deleted.
# state/kopia-orphans.json {v, mode (list|delete), result (running|ok|failed|busy), code, sources [{source, path, kind
# (share|app|vm|flash), name, snapshots, bytes (its newest complete snapshot), newest, why}], deleted, failed, refused}. A delete lists anew first
# and deletes only what is offered right then; what it deleted leaves setup-plan.json's kopia.sources too.
ORPH_FILE="$UB_STATE/kopia-orphans.json"
ORPH_CODE=""; ORPH_ROOT=""; ORPH_JSON="[]"; ORPH_DELETED="[]"; ORPH_FAILED="[]"; ORPH_REFUSED="[]"
ORPH_SHARES_OK="no"; ORPH_APPS_OK="no"; ORPH_VMS_OK="no"
declare -gA ORPH_SHARE=() ORPH_APPF=() ORPH_VMF=() ORPH_KAPP=() ORPH_KVM=()
UB_SHARES_INI="${UB_SHARES_INI:-/var/local/emhttp/shares.ini}"

orphans_write() { # orphans_write <result>
    local tmp="$UB_STATE/.kopia-orphans.json.$$" mode="list"
    [[ "$MODE" == "orphans_delete" ]] && mode="delete"
    if jq -n --arg mode "$mode" --arg result "$1" --arg code "$ORPH_CODE" --arg version "$UB_VERSION" \
        --argjson interface "$UB_INTERFACE" --argjson pid "$$" --argjson started "$SETUP_STARTED" --argjson now "$(date +%s)" \
        --arg identity "$KOPIA_ID" --argjson sources "$ORPH_JSON" --argjson deleted "$ORPH_DELETED" \
        --argjson failed "$ORPH_FAILED" --argjson refused "$ORPH_REFUSED" --arg log "$(basename "$LOG_FILE")" \
        '{v: 1, interface: $interface, version: $version, mode: $mode, pid: $pid, started: $started,
          finished: (if $result == "running" then 0 else $now end), result: $result, code: $code, identity: $identity,
          sources: $sources, deleted: $deleted, failed: $failed, refused: $refused, log: $log}' >"$tmp" 2>/dev/null; then
        chmod 600 "$tmp"; mv -f "$tmp" "$ORPH_FILE"
    else
        rm -f "$tmp"
    fi
}

# orph_known <map name> <folder>  -> the folder belongs to a unit that is there (a second of the same safe name: -<6 hex>)
orph_known() {
    local -n _m="$1"
    [[ -n "${_m[$2]:-}" ]] && return 0
    [[ "$2" =~ ^(.+)-[0-9a-f]{6}$ && -n "${_m[${BASH_REMATCH[1]}]:-}" ]]
}

# The units that are there: shares, apps (containers and Compose projects), VMs - and whatever settings.ini still names
orphans_units_load() {
    local n p out
    ORPH_SHARE=(); ORPH_APPF=(); ORPH_VMF=(); ORPH_KAPP=(); ORPH_KVM=()
    while IFS='|' read -r n p out; do
        [[ "$n" == app && -n "$out" ]] && { ORPH_KAPP[$out]=1; ORPH_KAPP[$(pkg_folder "$p")]=1; }
        [[ "$n" == vm && -n "$out" ]] && { ORPH_KVM[$out]=1; ORPH_KVM[$(pkg_folder "$p")]=1; }
    done < <(kopia_items)
    while IFS= read -r n; do [[ -n "$n" ]] && ORPH_SHARE[$n]=1; done < <(cfg_names share)
    while IFS= read -r n; do [[ -n "$n" ]] && ORPH_APPF[$(pkg_folder "$n")]=1; done < <(cfg_names app)
    while IFS= read -r n; do [[ -n "$n" ]] && ORPH_VMF[$(pkg_folder "$n")]=1; done < <(cfg_names vm)
    ORPH_SHARE[$UB_OFFICE_SHARE]=1
    [[ -n "${DUMPS_SHARE:-}" ]] && ORPH_SHARE[$DUMPS_SHARE]=1
    ORPH_SHARES_OK="no"
    if [[ -r "$UB_SHARES_INI" ]] && grep -q '^\[' "$UB_SHARES_INI" 2>/dev/null; then
        ORPH_SHARES_OK="yes"
        while IFS= read -r n; do [[ -n "$n" ]] && ORPH_SHARE[$n]=1; done \
            < <(sed -n 's/^\["\{0,1\}\([^"]*\)"\{0,1\}\]$/\1/p; s/^name="\(.*\)"$/\1/p' "$UB_SHARES_INI")
    fi
    ORPH_APPS_OK="no"
    if out="$(timeout 20 docker ps -a --format '{{.Names}}{{"\x1e"}}{{.Label "com.docker.compose.project"}}' 2>/dev/null)"; then
        ORPH_APPS_OK="yes"
        while IFS=$'\x1e' read -r n p; do
            [[ -n "$n" ]] && ORPH_APPF[$(pkg_folder "$n")]=1
            [[ -n "$p" ]] && ORPH_APPF[$(pkg_folder "$p")]=1
        done <<<"$out"
    fi
    ORPH_VMS_OK="no"
    if command -v virsh >/dev/null 2>&1 && out="$(timeout 20 virsh list --all --name 2>/dev/null)"; then
        ORPH_VMS_OK="yes"
        while IFS= read -r n; do [[ -n "${n// /}" ]] && ORPH_VMF[$(pkg_folder "$n")]=1; done <<<"$out"
    fi
    return 0
}

# orphans_unit <path in the container>  -> "kind<TAB>name<TAB>there" for a path in exactly the office's shape under the
# mount root (<share>, .apps/<folder>, .vms/<folder>, _flash), else returns 1. there: yes | no | unknown (Docker,
# libvirt or Unraid's share list couldn't be asked)
orphans_unit() {
    local p="$1" rel f
    [[ -n "$ORPH_ROOT" && "$ORPH_ROOT" != "/" && "$p" == "$ORPH_ROOT/"* ]] || return 1
    rel="${p#"$ORPH_ROOT"/}"
    if [[ "$rel" =~ ^\.apps/([^/]+)$ ]]; then
        f="${BASH_REMATCH[1]}"
        if [[ "$ORPH_APPS_OK" != "yes" ]]; then printf 'app\t%s\tunknown' "$f"; elif orph_known ORPH_APPF "$f"; then printf 'app\t%s\tyes' "$f"; else printf 'app\t%s\tno' "$f"; fi
    elif [[ "$rel" =~ ^\.vms/([^/]+)$ ]]; then
        f="${BASH_REMATCH[1]}"
        if [[ "$ORPH_VMS_OK" != "yes" ]]; then printf 'vm\t%s\tunknown' "$f"; elif orph_known ORPH_VMF "$f"; then printf 'vm\t%s\tyes' "$f"; else printf 'vm\t%s\tno' "$f"; fi
    elif [[ "$rel" == "$FLASH_SOURCE_NAME" ]]; then
        printf 'flash\t%s\tyes' "$rel"
    elif [[ "$rel" =~ ^[^/.][^/]*$ ]]; then
        if [[ "$ORPH_SHARES_OK" != "yes" ]]; then printf 'share\t%s\tunknown' "$rel"; elif [[ -n "${ORPH_SHARE[$rel]:-}" ]]; then printf 'share\t%s\tyes' "$rel"; else printf 'share\t%s\tno' "$rel"; fi
    else
        return 1
    fi
    return 0
}

# orphans_kopia_level <kind> <name>  -> 0 when settings.ini has the unit at a Kopia level (2.59: it is never offered,
# however old its last snapshot): a share mode = kopia, an app/VM kopia = yes (a second of the same safe name counts
# too), the flash mode = snapshot
orphans_kopia_level() {
    case "$1" in
        share) [[ "$(share_mode "$2")" == "kopia" ]] ;;
        app)   orph_known ORPH_KAPP "$2" ;;
        vm)    orph_known ORPH_KVM "$2" ;;
        flash) [[ "$(cfg "flash|mode" tar)" == "snapshot" ]] ;;
        *)     return 0 ;;
    esac
}

# orphans_kind <path in the container>  -> "kind<TAB>name<TAB>why" for an office source that may go, else returns 1.
# why: gone (the unit is no longer there) | not_offsite (2.59: it is there but no longer at a Kopia level - only its
# older snapshots lie in Kopia). What can't be asked offers nothing of its kind
orphans_kind() {
    local u kind name there
    u="$(orphans_unit "$1")" || return 1
    IFS=$'\t' read -r kind name there <<<"$u"
    case "$there" in
        no)  printf '%s\t%s\tgone' "$kind" "$name" ;;
        yes) orphans_kopia_level "$kind" "$name" && return 1; printf '%s\t%s\tnot_offsite' "$kind" "$name" ;;
        *)   return 1 ;;
    esac
}

# Kopia asked, the sources sorted out -> ORPH_JSON; ORPH_CODE says why not
orphans_scan() {
    load_settings || { ORPH_CODE="no_settings"; bad "settings.ini is missing"; return 1; }
    is_yes "$KOPIA_ENABLED" || { ORPH_CODE="kopia_off"; bad "Kopia is switched off in settings.ini"; return 1; }
    kopia_mounts_load
    if ! kopia_status_load; then
        if [[ "$KOPIA_UNREACHABLE" == "yes" ]]; then ORPH_CODE="kopia_unreachable"; bad "Kopia can't reach its repository"
        elif [[ "$KOPIA_RUNNING" == "yes" ]]; then ORPH_CODE="kopia_not_connected"; bad "Kopia is not connected to its repository"
        else ORPH_CODE="kopia_not_running"; bad "The Kopia container${KOPIA_CONTAINER:+ '$KOPIA_CONTAINER'} is not running"; fi
        return 1
    fi
    ORPH_ROOT="$(k_path "$MOUNT_ROOT")" && [[ "$ORPH_ROOT" != "/" ]] \
        || { ORPH_CODE="not_mapped"; bad "$MOUNT_ROOT is not mapped into the Kopia container on its own"; return 1; }
    orphans_units_load
    say "Units that are there: ${#ORPH_SHARE[@]} share(s) (Unraid's list: $ORPH_SHARES_OK), ${#ORPH_APPF[@]} app(s) (Docker: $ORPH_APPS_OK), ${#ORPH_VMF[@]} VM(s) (libvirt: $ORPH_VMS_OK)"
    local e=() js lines p n b t kn kk kname kwhy
    [[ "$KOPIA_RUN_UID" != "0" ]] && e=( -e HOME=/tmp )
    js="$(timeout "${UB_KOPIA_LIST_TIMEOUT:-60}" docker exec -u "$KOPIA_RUN_UID" "${e[@]}" "${KOPIA_ENV_ARGS[@]}" "$KOPIA_CONTAINER" \
              kopia --no-progress "${KOPIA_CFG_ARGS[@]}" snapshot list --all --json 2>>"$LOG_FILE")"
    jq -e 'type == "array"' >/dev/null 2>&1 <<<"$js" || { ORPH_CODE="list_failed"; bad "Kopia did not list its snapshots"; return 1; }
    lines=""
    # per path of this identity (none with a control character or a backslash): snapshots, the newest complete one's size and
    # start (none complete: size 0, the newest start of those that broke off)
    while IFS=$'\t' read -r p n b t; do
        [[ -z "$p" ]] && continue
        kn="$(orphans_kind "$p")" || continue
        IFS=$'\t' read -r kk kname kwhy <<<"$kn"
        lines+="$KOPIA_ID:$p"$'\x1f'"$p"$'\x1f'"$kk"$'\x1f'"$kname"$'\x1f'"$n"$'\x1f'"$b"$'\x1f'"$t"$'\x1f'"$kwhy"$'\n'
        say "  old ($kwhy)  $KOPIA_ID:$p - $n snapshot(s), newest $t"
    done < <(jq -r --arg u "$KOPIA_USER" --arg h "$KOPIA_HOST" "$KOPIA_JQ"'
                 [.[]? | select(.source.userName == $u and .source.host == $h and (.source.path | type == "string")
                                and (.source.path | explode | all(. >= 32 and . != 92)))]
                 | group_by(.source.path)[]
                 | ((map(select(whole)) | max_by(.startTime // "")) // {}) as $c
                 | [.[0].source.path, (length | tostring),
                    ((($c.stats.totalSize // $c.rootEntry.summ.size // 0) | if type == "number" then floor else 0 end) | tostring),
                    ($c.startTime // (map(.startTime // "") | max))] | @tsv' <<<"$js")
    ORPH_JSON="$(printf '%s' "$lines" | jq -Rn '[inputs | select(. != "") | split("\u001f")
        | {source: .[0], path: .[1], kind: .[2], name: .[3], snapshots: (.[4] | tonumber), bytes: (.[5] | tonumber), newest: .[6], why: .[7]}]')" \
        || { ORPH_CODE="list_failed"; ORPH_JSON="[]"; return 1; }
    ok "$(jq length <<<"$ORPH_JSON") old source(s) of the office in the repository that may go"
    return 0
}

# orphans_delete <file: a JSON list of sources>  -> deletes every one that is offered right now, nothing else
orphans_delete() {
    local -a want=() del=() fail=() refused=()
    local src
    mapfile -t want < <(jq -r 'if type == "array" then .[] | strings else empty end' "$1" 2>/dev/null | LC_ALL=C sort -u)
    [[ ${#want[@]} -gt 0 ]] || { ORPH_CODE="nothing_chosen"; bad "No source chosen ($1)"; return 1; }
    say "Deleting in the Kopia repository (the space is freed at Kopia's next maintenance):"
    for src in "${want[@]}"; do
        [[ -z "$src" ]] && continue
        if ! jq -e --arg s "$src" 'any(.[]; .source == $s)' >/dev/null 2>&1 <<<"$ORPH_JSON"; then
            wrn "not offered - left alone: $src"; refused+=( "$src" ); continue
        fi
        say "  kopia snapshot delete --all-snapshots-for-source $src --delete"
        if kopia_x snapshot delete --all-snapshots-for-source "$src" --delete >>"$LOG_FILE" 2>&1; then
            ok "deleted: $src"; del+=( "$src" )
        else
            bad "deleting $src failed (see the log)"; fail+=( "$src" )
        fi
    done
    local j='if . == [""] then [] else . end'
    ORPH_DELETED="$(printf '%s\n' "${del[@]}" | jq -Rn "[inputs] | $j")"
    ORPH_FAILED="$(printf '%s\n' "${fail[@]}" | jq -Rn "[inputs] | $j")"
    ORPH_REFUSED="$(printf '%s\n' "${refused[@]}" | jq -Rn "[inputs] | $j")"
    ORPH_JSON="$(jq --argjson d "$ORPH_DELETED" 'map(select(.source as $s | $d | index($s) | not))' <<<"$ORPH_JSON")"
    [[ ${#del[@]} -gt 0 ]] && kopia_count_save orphans      # 2.53: the office's own deleting is no emptied repository
    # the plan's list of old sources: what is gone from the repository leaves it (the page reads it)
    local plan="$UB_STATE/setup-plan.json" tmp="$UB_STATE/.setup-plan.json.$$"
    if [[ ${#del[@]} -gt 0 && -f "$plan" ]]; then
        if jq --argjson d "$ORPH_DELETED" 'if (.kopia.sources | type) == "array"
                 then .kopia.sources |= map(select(.source as $s | $d | index($s) | not)) else . end' "$plan" >"$tmp" 2>/dev/null; then
            chmod --reference="$plan" "$tmp" 2>/dev/null; mv -f "$tmp" "$plan"
        else
            rm -f "$tmp"
        fi
    fi
    [[ ${#fail[@]} -eq 0 ]]
}

##############################################################################
# Sequence
##############################################################################
# The engine's lock (lib/common.sh, "Who holds the lock"): opened without truncating it - only the one
# that gets it touches it and notes itself in state/lock-holder.json. Busy: say who has it, exit 75.
exec 9>>"$UB_STATE/lock"
if ! flock -n 9; then
    ub_holder_read
    case "$HOLDER_KIND" in
        backup|check|dryrun) echo "backup.sh is running right now ($HOLDER_KIND$( (( HOLDER_STARTED > 0 )) && date -d "@$HOLDER_STARTED" '+, started %Y-%m-%d %H:%M')) - start setup.sh later." ;;
        setup)   echo "Another setup.sh is running right now${HOLDER_MODE:+ ($HOLDER_MODE)} - start setup.sh later." ;;
        restore) echo "A restore${HOLDER_WHAT:+ of $HOLDER_WHAT} is going on right now - start setup.sh later." ;;
        *)       echo "Another program holds the engine's lock ($UB_STATE/lock) - start setup.sh later." ;;
    esac
    # 2.51: the office waits for the list or the deletion - it learns at once that nothing happened
    [[ "$MODE" == orphans* ]] && { ORPH_CODE="busy_$HOLDER_KIND"; SETUP_STARTED="$(date +%s)"; orphans_write busy; }
    exit 75
fi
touch "$UB_STATE/lock"
ub_holder_write setup "$MODE" "$TS" ""
trap ub_holder_clear EXIT
if [[ "$MODE" == "plan" || "$MODE" == "apply" || "$MODE" == "forget" ]]; then
    SETUP_STARTED="$(date +%s)"
    setup_status_write running
    trap setup_end EXIT
elif [[ "$MODE" == orphans* ]]; then
    SETUP_STARTED="$(date +%s)"
    orphans_write running
    trap 'rc=$?; orphans_write "$( (( rc == 0 )) && echo ok || echo failed)"; ub_holder_clear' EXIT
fi

say "${C_B}$UB_NAME $UB_VERSION - setup ($MODE) on $(hostname -s)${C_0}"
[[ "$MODE" != "check" && "$MODE" != "plan" && "$MODE" != "forget" && "$MODE" != orphans* ]] && { STEP_ID=environment; recover_interrupted_run; }
case "$MODE" in
    check)
        STEPS=1; run_check ;;
    forget)
        STEP_ID=forget; step_forget || exit 1 ;;
    orphans)
        STEP_ID=sources; orphans_scan || exit 1 ;;
    orphans_delete)
        STEP_ID=sources
        [[ -n "${UB_ORPHANS:-}" && -f "$UB_ORPHANS" && ! -L "$UB_ORPHANS" ]] || { ORPH_CODE="nothing_chosen"; bad "--orphans-delete needs the file of the sources chosen"; exit 1; }
        orphans_scan || exit 1
        orphans_delete "$UB_ORPHANS" || exit 1 ;;
    kopia)
        STEPS=1
        load_settings || { echo "settings.ini is missing - run setup.sh without --kopia first"; exit 1; }
        is_yes "$KOPIA_ENABLED" || { echo "Kopia is switched off in settings.ini - to switch it on, run setup.sh without an option."; exit 1; }
        old_keep
        for k in "${!CFG[@]}"; do P[$k]="${CFG[$k]}"; done
        HAVE_SETTINGS="yes"
        mapfile -t SH < <(cfg_names share)
        inv_scan; parts_zfs_whole; docker_load; vm_load; parts_look
        step_kopia && { write_settings; apply_kopia_policies; step_kopia_sources; } ;;
    plan)
        STEP_ID=environment; step_environment
        STEP_ID=basis;       step_basis
        STEP_ID=offsite;     step_offsite
        STEP_ID=shares;      step_shares
        STEP_ID=containers;  step_containers
        STEP_ID=vms;         step_vms
        STEP_ID=databases;   step_databases
        STEP_ID=general;     step_general
        STEP_ID=partners;    step_partners
        STEP_ID=kopia;       step_kopia || true
        STEP_ID=sources;     step_kopia_sources
        STEP_ID=plan;        plan_write ;;
    interactive|auto|apply)
        STEP_ID=environment; step_environment
        STEP_ID=basis;       step_basis
        STEP_ID=offsite;     step_offsite
        STEP_ID=shares;      step_shares
        STEP_ID=containers;  step_containers
        STEP_ID=vms;         step_vms
        STEP_ID=databases;   step_databases
        STEP_ID=general;     step_general
        STEP_ID=partners;    step_partners
        STEP_ID=kopia;       step_kopia || true
        STEP_ID=write
        hdr "Writing"
        explain <<'TXT'
settings.ini is first written to a temporary file, loaded again and checked; only if
it has no errors does it replace the old one (the old one goes to state/). Then
setup.sh compares every Kopia policy with what is wanted and changes only the differences
(adding/removing ignores one by one instead of setting everything anew).
TXT
        if interactive && ! ask_yn "Write settings.ini now?" y; then
            say "Nothing written."; exit 0
        fi
        if ! write_settings; then
            say "settings.ini was NOT written - aborting."; exit 1
        fi
        STEP_ID=policies; apply_kopia_policies
        STEP_ID=sources;  step_kopia_sources
        STEP_ID=finish;   step_finish
        summary ;;
esac
exit 0
}

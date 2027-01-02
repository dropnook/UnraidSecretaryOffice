# Unraid Secretary Office — the full guide

What each desk does for you, what happens end to end, and where the office keeps what.
The short version is the [README](../README.md).

<a name="reception-team"><picture><source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/dropnook/UnraidSecretaryOffice/main/docs/screenshots/reception-dark.png"><img src="https://raw.githubusercontent.com/dropnook/UnraidSecretaryOffice/main/docs/screenshots/reception-light.png" alt="The reception: the whole team at a glance"></picture></a>

## The staff

Each desk is one person with one job. Hire only the ones your server needs.

| | Desk | What they do for you |
|---|---|---|
| 💾 | **Mr. Backupsy** | Backs up shares, apps and VMs on your schedule: locally, to a partner office, offsite with Kopia. |
| 📦 | **Mr. Restori** | Brings back databases, folders, shares, files, templates and VMs, and proves it with a drill. |
| 🍿 | **Jack Streamer** | Puts on the fast pool what each person watches next (Emby, Jellyfin, Plex), so the array disks sleep. |
| 🚚 | **Ms. Moverelli** | Keeps the pool at one limit: moves the oldest files to the array, leaves alone what should stay. |
| 👥 | **The Team Lead** | Suggests whom to hire, lists what is left to do, pairs partner offices. |
| 📸 | **Ms. Snapshotini** | Every ZFS, btrfs and VM snapshot: create, delete, rename, hold, schedules with a retention. |
| 🏮 | **The Night Watchman** | Says how securely the server stands, writes down what is different from normal, says who woke your disks. |
| 🩺 | **Dr. Hippocrash** | Your disks in plain words: SMART values, what you would lose if one failed today, a disk record with every partition table, and in an emergency what to leave alone. |
| 🧹 | **Ms. Dustdevil** | Shows how full everything is and clears away what nobody uses, into a storeroom first. |
| 📝 | **Ms. Protocolli** | Reads every log, counts errors and warnings, says what fills /var/log. |
| 💼 | **The Consultant** | Installs the tools the office relies on with you, a preview first. |
| 🌀 | **Fanboy** | Steers the fans in zones by what really gets warm, and gives them back when he stops. |

**Hiring and letting go:**

- A fresh office has only the Team Lead. He looks at your server and suggests whom to hire.
- Jack Streamer comes only with Ms. Moverelli. Mr. Restori asks to come with Mr. Backupsy.
- Letting a desk go clears away everything it set up and kept here: its settings, its schedule, its waiting jobs, its
  notes. Hired again, it starts fresh. The one exception: Mr. Backupsy's settings stay — Mr. Restori finds the backups
  with them. What isn't the desk's stays too: snapshots, the backup copies, what lies on a pool, what the Consultant
  installed.
- Nothing of a desk that was let go stays in the office's data folder — its folders, its notes, the copies updates kept.
- Letting Ms. Dustdevil go deletes her storerooms for good, with everything in them — the same places and checks as
  the plugin's remove.
- Letting Mr. Restori go deletes what he set aside for good: his hidden set-aside places, and the earlier versions he
  put aside beside what he restored (folders, a share's dataset with its snapshots) — only those of restores that went
  through; one that failed or was cut keeps its set-aside, and a dataset that carries Mr. Backupsy's snapshots stays.
  Then his records of his restores. So it deletes more than the plugin's remove, which keeps those earlier versions.
- Letting Ms. Moverelli go puts Unraid's own mover schedule back as it was.
- Mr. Backupsy's *Let go* can also clear away his packages (into the storeroom) and his local snapshots.
- Letting Jack Streamer go can bring what he laid out back to the array.
- Letting Jack Streamer or Ms. Moverelli go also clears away what an interrupted run of theirs left in a share (a film on
  both sides, a half-done copy): only where the original is surely still there and the copy holds nothing else
  (compared byte for byte). A sleeping disk may wake once for this. Anything unclear stays, named in the office's log.

Every desk that works on its own has a tile *Schedule*: the next run, the schedule in words, how the last run ended.

## What happens, end to end

### The scheduled backup

At the time you chose, the backup runs on the server. The office needn't be open.

The steps, as Mr. Backupsy's page shows them:

1. **Look around:** what is there, what is new.
2. **Database dumps:** VMs set to shut down go down. Nextcloud goes into maintenance mode.
   The apps that write into backed-up shares stop, and their databases are dumped and checked.
   Each app and VM gets a fresh **package** in the backup place: templates or compose files, dumps, VM configuration.
3. **Snapshots:** VMs set to freeze or pause are held for a few seconds.
   ZFS and btrfs **snapshots** freeze the shares, the packages and the VMs' disks. Then everything starts again.
4. **Partners:** the snapshots of what you chose go to your **partner office**. After the first time, only what changed.
5. **Offsite:** Kopia uploads from the snapshots, encrypted, to your storage (S3, Backblaze B2, SFTP, WebDAV, a NAS …).
   The flash first, then the apps, then the shares and VMs, the smallest first.
   A slow upload is never ended. When the storage has not answered for some minutes and nothing arrives any more, Mr. Backupsy
   ends that upload, skips the later ones to that target, finishes the rest and tells you. The next run goes on from there.
   Is it gone before the run already, his page says so: Kopia still knows its repository. Never set up a new one then.
6. **Tidy up:** old snapshots go by your retention. A failed run, or one with warnings, lands in Unraid's notifications.

**Who goes first.** The engine does one run at a time:

- The scheduled backup and Ms. Moverelli's run never share a minute. Whoever starts first goes first.
- When her run is going, the scheduled backup waits until it is done.
- When the backup is going, her scheduled run waits until steps 1 to 3 are done.
  When the backup reads a share she moves without a snapshot, she waits for the whole backup.
- Started by hand, neither waits: the start is refused while the other runs.
- A restore, a drill, the setup or an earlier run still going: the scheduled backup is skipped and says why.

**Something new on the server**, until you decide in the setup:

- A new folder in a data share goes with its share. A new folder in appdata or domains follows its app or VM.
- A new share is not backed up at all, not even locally, until you decide. It waits in the setup, marked «new».
- A new app or VM, or a folder of none, is only in the local snapshots of the share it lies in, and waits there too.
  One exception: a new app that shares a folder with another app. When `appdata` itself goes offsite and that folder
  with it, the new app's own folder goes too.
- *Apply* shows each new thing with two answers beside its proposal, also for all of them at once. *No, for good*: he asks no more
  about it. An app or VM is then «off», a share is not backed up; a folder in a share that is backed up stays in the local snapshot
  and only doesn't go to USB, NAS or cloud. *Decide later*: everything stays as it is, and you can take in one new share alone.
- *No to all, for good* also stands above the steps of the setup, for everything new at once, what you left open included. Nothing changes before
  *Apply*, also when you close the page, and *Discard* takes it all back. What is backed up already, and what you chose by hand, is never part of it.
- What you left open stands on the overview in one quiet line with the way there; the orange box names only what you said nothing
  about yet. After 30 days Mr. Backupsy reminds you once.
- A new container keeps running during the run; a new VM is not held.

**An app at «local + offsite»** gets a Kopia source of its own. Its folder in appdata goes into that source with it;
appdata itself stays where it is, unless you choose offsite for the whole share.

**On a new server with an old repository.** Until the first backup here, his setup shows on each share, app, VM and the
flash that had a source in Kopia before what Apply does with it: «Continues the old source …», with its last copy and,
for a share or VM, the size here — «not back yet?» when far less is here than in that copy; or «Offsite on <server> …»
while it stays local, with *As before* to choose offsite again. Nothing goes offsite before you choose it. A source that
goes on keeps its old copies only as long as its retention says. So *All as before* in the box above continues only what
is surely back: its size is known here and in its last copy, and at least half of it is here. What isn't back, what waits
for a share that isn't, and what nobody knows the size of (an app; a share on array disks until *Measure sizes*) stays out
and is named; a row's *As before* asks first when it would take such a share along, and *Apply the settings?* names in
red what goes on although less is here. The apps installed here again have a button of their own, *These apps as before*:
nobody can measure their data, so that click is your yes for them.

**Stopping.** *Stop the run* ends a run cleanly. Its card says what it still waits for.
Stopping the array ends it cleanly too. What it stopped comes back right after the array starts.

**Retention at a glance.** Three places keep your backups for a while:

- Local snapshots: the newest ones, then the newest of each week and month — for all, or per share or VM. «7 4 6» keeps the
  7 newest: eight backups on one day, and the first of them is gone. btrfs keeps whole days.
- Offsite (Kopia): latest, hourly, daily, weekly, monthly, yearly — for all, or per share, app and VM.
- A partner office: by its own rule, set on its side when you paired.

Mr. Backupsy's tile *Retention* shows what is kept where, per share, VM, app and the flash.

The whole run at a glance ([BPMN source](diagrams/backup-run.bpmn), [German](diagrams/backup-run.de.svg)):

<a name="diagram-backup-run"><img src="diagrams/backup-run.svg" alt="A backup run: Mr. Backupsy, Ms. Moverelli's run, apps and VMs, the partner office and the offsite upload as lanes"></a>

What a new folder inherits ([BPMN source](diagrams/new-folder.bpmn), [German](diagrams/new-folder.de.svg)):

<a name="diagram-new-folder"><img src="diagrams/new-folder.svg" alt="A new folder: in a data share it inherits the share&#x27;s level; in appdata or domains the level of its app or VM; for a new app or VM, or none, it stays local and waits for your decision"></a>

<a name="backup-run"><picture><source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/dropnook/UnraidSecretaryOffice/main/docs/screenshots/backup-dark.png"><img src="https://raw.githubusercontent.com/dropnook/UnraidSecretaryOffice/main/docs/screenshots/backup-light.png" alt="Mr. Backupsy: a run going on — its steps, its offsite sources, how long still"></picture></a>

### A USB disk

A USB disk at the server is a second place for every backup. You add it under *Set up…* → *Targets* → *Add target…* →
*USB disk*. The office checks the disk, shows what it will format and waits for your tick. Then each backup also goes there.
The office mounts the disk itself, only while it uses it. Unplug it only while its row says neither *being written* nor
*being read*. A backup that doesn't find it goes on without it and says so.

**The disk must be empty, without a file system.** A disk you buy usually comes formatted: the office refuses it, even when
no file is on it. Delete its partitions on a PC, or on the server:

1. Install two plugins from the Apps: *Unassigned Devices* and *Unassigned Devices Plus*. Without the second one the
   switch of step 2 isn't there.
2. In the settings of Unassigned Devices switch *Destructive Mode* on.
3. On the Main page click the red X beside the disk itself, not the one beside its partition, and confirm. The question names only
   the device (`/dev/sde`): compare it with the disk's row first when more than one USB disk is plugged in.
4. Don't click *Format* there afterwards. Switch *Destructive Mode* off again.
5. If Kopia's container was running while you installed the plugins, restart it on the Docker page: until then it doesn't see
   the USB disk, nor any new snapshot.
6. In the office click *Look again*. It may still say that the disk isn't blank; its own formatting comes next anyway.

**A disk that was a target before** needs none of this. *Add target…* recognises it and offers to *take it up again* with
everything on it; erasing it is the second choice. Its retention comes back with it. Where the server doesn't know it, no
backup deletes an old state on the disk until you set one, in the setup at this target.

**A disk with plain files that fills up** keeps taking what still fits: small changes go on, a share that doesn't fit is named.
2 GB always stay free on it.

There are two ways to keep the copies on it. You choose once, before formatting:

| | Encrypted (Kopia) | Unencrypted (files) |
|---|---|---|
| Who can read it | only who has the password from the recovery sheet | anyone who has the disk: app passwords, databases and the Unraid stick too |
| What you need to read it | Kopia and the password | any current Unraid or Linux, no password, not even this office |
| Room | least: compressed, equal parts stored once | unchanged files take room once, a changed or renamed file is copied as a whole; every state of a VM is a full copy |
| Silent damage | Kopia's check finds it | read errors are noticed, not every flipped bit |

Kopia is the default. If you want both certainty and easy reading, use two disks.

**States on an unencrypted disk.** Each backup makes one state for every share, app and VM: a folder with its date,
complete in itself. *Targets* shows how many there are and how many are kept. An unfinished copy is never shown as a state.

- *Shares, apps and flash* keep days, weeks and months. An unchanged file lies on the disk once, however many states show it:
  states don't replace a second disk. A large file that changes every time (a disk image, a catalogue) is named there, because
  every state holds it whole. The office never leaves it out on its own.
- *VMs* have a number of their own: so many full copies of each, 2 unless you change it. Every state is a full copy, even
  when the VM didn't change, so no state depends on another. The new copy is completed first, then the oldest goes at once:
  between two backups there are as many as you set, while one is written one more. Beside the number stands what that takes and what the disk has. For many states of a VM
  take a Kopia target.

The office never deletes a state because the disk is full; it warns. The disk's row under *Targets* then says since when it is full, how
much was free at the last backup and what has no copy on it; the time left of a running backup is reckoned without that disk. Three things wait for you there:

- *More than half of it is missing.* The states from before the first loss stay until you say *That's right*. Newer ones the retention thins out as
  usual: of several states of one day, at most the newest stays - what was only in the others is gone then. If it isn't right, get the files back first.
- *No new state*, with the reason: a disk that isn't mounted, a file that can't be read, a folder that is suddenly empty.
- *No longer backed up.* A share you took out of the backup keeps its states on the disk. *Delete states…* frees the room.

**Reading an unencrypted disk without the office.** Plug it into a current Unraid or Linux and mount it read-only (the
file system is XFS; Windows and macOS can't read it). `LIESMICH - README.txt` on the disk says what lies where:
`<server>/Shares/<share>/<date>/`, and the same for `Apps`, `VMs` and `Flash`. Copy out what you need and change nothing on it.
With the office it is easier: Mr. Restori's section *USB disks* lists the states, also on another server.

**What it protects against.** The level *USB disk* stands between *local* and *offsite*. It covers a broken disk and a
deletion, not a fire, a theft or a power surge in the same room. The office counts it from the complete states that lie
on the disk, not from a run that said it went well. A state with an unconfirmed loss, or one copied while something was
writing, counts too, and says so. For the rest you need a copy elsewhere: a partner office or Kopia in the cloud.

### Getting something back

Mr. Restori lists every app, VM and share with what can come back from where, with dates.
The sources: its package, the local snapshots, the offsite copy (Kopia), a partner office.

At the top a link opens the public [backup guide](https://uso.dropnook.app/backup/): which backup helps against what.
Mr. Backupsy's *Set up* and *Onto a new server* have one too. It is a plain link, in German or English; the office loads nothing from there.

- **A database, the templates, a VM's configuration:** he first shows exactly what will happen, step by step.
- **A share** no app uses comes back whole (what is there goes aside first) or folder by folder.
  Into an empty share everything goes straight in, in one copy; what uses the share stops until it is done. If the copy
  breaks off, the share is marked *not complete* and *Continue copying…* copies only the rest. What you save in the share
  meanwhile stays, and he names it.
- **Single files and folders:** *Files in it…* browses a local snapshot, a Kopia snapshot or a partner's copy.
  What you pick comes back next to what is there, swapped in, or into a restore folder.
  Ms. Snapshotini's page leads to it too, from any ZFS snapshot of a share, however old.
- **From a partner:** a row pulls the copy that holds it. A pulled whole share can be *swapped in* as the share.
- **All VM definitions:** *Everything back into libvirt.img*, once the VM service is off. The old image stays aside.

How he works:

- He starts only when you confirm. One restore at a time, never during a backup.
- A state in which a folder is empty only because its data lay in a ZFS dataset of its own is no source: he says how many
  there are and takes the next one that really holds something. A folder that really was empty stays restorable. In a whole share, and
  when a partner's copy is swapped in, he names such folders before the start and in the result.
- A share's own top folder gets its owner and rights back too, when the share is empty. In one with content he only says the
  difference, with the command.
- A Nextcloud's copy is made in maintenance mode. He switches it off once its container runs and answers, up to seven days after
  the restore. If the image is newer than the data, Nextcloud may want `occ upgrade` first: he says so, with the command.
- An app whose containers came from no template and no compose file gets only its data back. He lists what the package knows to make
  them again: image, folders, ports, network, and the names of the variables (their values can be passwords).
- What he replaces goes aside, never deleted. *Put back* in «Restored» undoes a restore, also a failed one. Only a copy of more
  than 60 entries into an empty share has none; he says so before. «Restored» has a
  filter bar like every list: words, the kind of restore, how it ended (done, failed, put back …).
- He never starts or recreates a container. He says what to click.
- A restore with no sign of life for 30 minutes is said to hang. He never ends it himself.

<a name="restore-files"><picture><source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/dropnook/UnraidSecretaryOffice/main/docs/screenshots/restore-files-dark.png"><img src="https://raw.githubusercontent.com/dropnook/UnraidSecretaryOffice/main/docs/screenshots/restore-files-light.png" alt="Mr. Restori&#x27;s «Files in it…»: a snapshot chosen, a holiday folder of family videos with its folders and files, two files ticked for «Restore…»"></picture></a>

**The flash** has a tile of its own: when its archive was made, how big it is, where it is kept.
*Download…* hands you the archive after a dialog that says what it holds (the Unraid licence key, password hashes).

**Kept for <partner>** shows what this server keeps of a partner office, with a filter bar like every list (words, kind, «only with
apps or VMs»). *Start here…* first makes an independent copy on the same pool; the partner's copy stays as it is.
On an app's or VM's own row it brings back that app or VM: its folder comes into its share (e.g. `domains/<VM>`) and it is set
up there — whatever else the share holds stays untouched. It is refused, by name, only when its folder is already here with
content (then *Set it up beside* as `<folder>.from-<partner>` is offered) or a VM of that name is already defined. A disk of the
VM outside its folder doesn't come and is named; an ISO is taken from here when it is here.
On a share's row it brings back the share: into an empty share all of it; into a share that already holds data only the ticked
apps and VMs, each into its own folder where there is none yet, and nothing else of the share.
A database has a row of its own there: its data lies in the share's copy, its dump and template in the partner's backup place.
The row says what is there and what is missing. He does not start it from both at once; *Files in it…* gets the files.

<a name="restore-shares"><picture><source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/dropnook/UnraidSecretaryOffice/main/docs/screenshots/restore-shares-dark.png"><img src="https://raw.githubusercontent.com/dropnook/UnraidSecretaryOffice/main/docs/screenshots/restore-shares-light.png" alt="Mr. Restori&#x27;s tiles — apps, VMs, shares, databases, the partner offices, the flash, offsite, the drill — and his shares: each with its local snapshots, its copy at a partner and the app that uses it"></picture></a>

### The restore drill

The drill proves that what Mr. Backupsy keeps really comes back.

- **When:** once a month, or every week on a day you choose, between 00:00 and 07:00, right after a backup that went
  well. Or whenever you press *Practise now…*.
- **What:** he reads every package in full and plays the database dumps into throwaway containers without network.
  He checks the media servers' database copies and the VMs' disks.
- **Offsite:** he streams a sample back (as many GB as you allow) and compares it with the local snapshot.
- **Result:** each app and VM gets a **certificate**: which level is proven, from which copy, when.
- It wakes no disk, never runs during a parity check, ends before the next backup and cleans up after itself.
- What it left unchecked comes first next time.
- It doesn't check copies on a USB disk or another extra target, nor those at a partner; the section names yours. Whether they
  come back shows only a restore: bring something small back from there now and then.
- A VM or share you deleted together with its snapshots counts as deleted, nothing to practise. In doubt the warning stays: the
  VM is still there, its pool is missing or new, or the VM service knows none of your other VMs. So after deleting your only
  backed-up VM you go on seeing the warning.
- The package of an app that is gone is named. *Into the storeroom* on Mr. Backupsy's page puts it away.

<a name="restore-drill"><picture><source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/dropnook/UnraidSecretaryOffice/main/docs/screenshots/restore-drill-dark.png"><img src="https://raw.githubusercontent.com/dropnook/UnraidSecretaryOffice/main/docs/screenshots/restore-drill-light.png" alt="Mr. Restori: the drill passed — the level per app, the databases played back"></picture></a>

<a name="new-server"></a>
### Onto a new server

When a server is gone or replaced, Mr. Restori's *Onto a new server* is the whole way.
**Print it on the old server while it still runs:** it has your own values in every command. Passwords and keys aren't
on it, they belong in your password manager. This is the same way with example values:

1. **Unraid and the Unraid licence** — Unraid's own job. From the flash archive take only single pieces
   (a plugin's settings, the go file, User Scripts), never super.dat, the Unraid licence key or network.cfg blindly.
2. **Docker and the first shares.** Create `UnraidSecretaryOffice`, `appdata` and, if you had VMs, `domains` under *Shares →
   Add Share*, spelled exactly like this. Did your apps use a Docker network of their own? Then set *Settings → Docker →
   Preserve user defined networks* to *Yes* first (it shows only in the *Advanced View*), else Unraid removes it whenever Docker stops or starts. Then switch Docker on.
3. **Get the backup place back.** It holds your apps' templates and database dumps, your VMs' definitions and your shares'
   settings. From a partner office you install the office first, then at the Team Lead's *Start from a partner's copy…*.
   From Kopia you fetch it before you install the office:
   - **a) Install Kopia:** *Apps* → «kopia» by imagegenius. Leave the name `kopia`, *Remove* «Path: /source», give it
     a PASSWORD of your own. Under *Show more settings* set PUID and PGID to 0.
   - **b) A path for each share:** *Container Path* `/restore/appdata`, *Host Path* `/mnt/user/appdata`, *Access Mode*
     *Read/Write*, and the same for the other shares. Don't take `/mnt/user` as a whole. Is your repository in a folder
     and not with a storage provider? Then Kopia needs a path to that folder too.
   - **c) Connect to the old repository** in the KopiaUI. Its user name is `kopia`, the password is your PASSWORD. Choose
     the same storage, enter its keys and press *Next*; only then does it ask for the repository password. Does it offer «Create New Repository»?
     Then don't go on: Kopia found no repository there.
   - **d) Find the source** in Unraid's terminal. Look for the line that ends in `/UnraidSecretaryOffice`, for example
     `root@kopia:/uso/UnraidSecretaryOffice`:

     ```
     docker exec kopia kopia snapshot list --all --max-results 1
     ```

     No copy under a line? Then the last one broke off. The commands take the last whole one.
   - **e) Fetch the backup place,** with what your line says before `/UnraidSecretaryOffice`. The command overwrites
     nothing and deletes nothing:

     ```
     docker exec kopia kopia snapshot restore --mode=local --no-overwrite-directories --no-overwrite-files --no-overwrite-symlinks "$(docker exec kopia kopia snapshot list --json 'root@kopia:/uso/UnraidSecretaryOffice' | jq -r 'map(select(.incomplete | not))[-1].id')"'/backup' '/restore/UnraidSecretaryOffice/backup'
     ```

     Was the backup place in another share? Then write `/<share>` instead of the first `/UnraidSecretaryOffice`, and
     `/unraid-backup` instead of the first `/backup`. The last part stays.
   From a backup disk (USB) you install the office first (step 4), and Kopia too if the disk is encrypted (the Consultant's
   template maps the disks' folder). Plug the disk in, then Mr. Restori's *USB disks* → *Look for backup disks* →
   *Connect for restore…*, for an encrypted one with the password from its recovery sheet. Nothing about your files on it changes. *Fetch
   the backup place…* first, then the shares. While its row says *being read*, leave the disk plugged in. *Take over…* is a
   separate step for when this server shall write to the disk from now on.
4. **Install the office** and hire Mr. Restori. He looks for the packages himself. Mr. Backupsy comes only in step 6.
5. **Bring everything else back.** First the other shares. Then the apps, for each one first the data folder, then its own
   Docker network if it had one (without it Unraid puts the container on *None*, without a word; he gives the command, except for
   one whose addresses are your LAN's: that was probably macvlan or ipvlan, make it as that again), then the template, then the
   first start. Then the VMs: switch the VM service on (*Settings → VM Manager*), then the disks, then the definition.
   Mr. Restori's rows have the commands. A folder in a fetched `appdata` that belongs to no app of the last backup (an app you
   had stopped using, say) is named too, with the way to its place.
   Never bring `appdata` back as a whole: the new folders of Kopia and the office are in there too.
6. **Only now the backup.** Give Kopia its old path to read from again, with the same *Container Path* as before
   (`/uso` ← `/mnt/addons/UnraidSecretaryOffice/snapshots`, *Read Only - Slave*). Is something you still need not back
   yet? Bring it back first. Then Mr. Backupsy → *Set up…* ([his setup on a new server](#the-scheduled-backup)). His
   first backup here moves the packages it finds aside, whole, into a folder
   `found-<day>` in the backup place — nothing of them is overwritten or deleted. From there Mr. Restori offers their
   apps and VMs; the old flash archive, the VMs' configuration (`server/libvirt.tar.gz`) and the list of shares lie there
   without being offered: take what you need of them before, or from that folder. One exception: if his data folder came
   back with appdata and the old server never ran version 1.99.8, those packages count as this server's own, and his
   first run replaces the ones of the same apps and VMs.
7. **What does not come back:** a share or VM with only local snapshots comes back empty. The section names them.
   With only a partner left it also names the shares that never were at the partner, and where they lay last.
   An app or VM at a partner is only its own dataset: a second folder, a share it only uses (your media) and datasets
   inside it aren't in that copy. The section names them too, and says so where it can't know.
   After your first setup here the list stays at the top of *Onto a new server*, line by line, until you tick it off. It then also
   names what had a copy and isn't on this server yet, and says beside each line what is here already.
   ACLs and extended attributes aren't in Kopia. Did you set some yourself? Then set them again.

## Partner offices

Two Unraid servers with the office — yours and a friend's or family member's — can keep each other's backups.

**Pairing** at the Team Lead:

1. *Add a partner…* on one server gives a block to paste on the other.
2. *Accept a partner…* there sets the rules once: the pool, a quota, the retention. It answers with a block.
3. *Paste the partner's answer…* on the first server. Both show the same safety code: nobody changed a block.

**Sending:**

- The level **local + partner** per share and VM in Mr. Backupsy's setup says what goes.
- **The backup place goes along:** with the first share or VM for a partner, the setup sets the backup place to *local + partner*
  too, and says so there and before *Apply*. It holds the packages, dumps and server settings, and the flash archive when you
  keep one there (the Unraid licence key, password hashes). Set it back to *local* if you don't want that: with *Apply* he keeps to it,
  per partner. The whole share goes. If it holds other things than the backup place, he asks and sends nothing by himself.
- Settings saved earlier stay as they are. When shares go to a partner and the backup place doesn't, or can't, his page says so.
- A database has its package only in the backup place. Without it the partner has that database's data, but no dump or template.
- With every backup, their ZFS snapshots go to the partner through SSH. After the first time, only what changed.
- Over a slow path several shares go at once, but only while that makes the copy faster.
- The partner's door takes them up to the quota and keeps them by its own retention. You can't delete them there;
  the partner can, one at a time on Ms. Snapshotini's page.
- What really arrived shows as «+ partner» on Mr. Backupsy's page. An app counts as there only with its package; else it says
  «data only».
- Only ZFS datasets of their own travel. ZFS only, on both sides.
- **A dataset inside a share, an app or a VM stays here;** the rest goes. Mr. Backupsy names it before *Apply*, once as a warning in
  the backup that first goes without it, and from then on beside «+ partner». The local snapshots, Kopia and a USB disk take it along.
- How much of the quota is used stands on his page under *Sent to partners*, as the partner said it last. Is it full, the backup
  says so with those numbers; only somebody at the partner can raise it or free space. Have it raised first: after a loss the earlier
  copy kept there can be the only complete one, until the newer one has got through.
- **Kopia's own cache** (`appdata/kopia/cache`) travels with appdata and can be gigabytes, after a restore above all. He says so
  from 1 GB on. To keep it here, give the container a folder for it in a share that goes to no partner. If it lies in the folder with
  Kopia's keys, the way for the keys keeps both here.
- The partner can read the copies. Kopia to the partner's server is the encrypted way. **Kopia's keys** (`appdata/kopia`: the storage key and
  the repository password) would travel with appdata and be readable there. Mr. Backupsy says so before *Apply* and in Kopia's row in the setup.
  The button there makes the folder a dataset of its own; it then stays here, and the backup doesn't warn about it. The partner's copy is
  without that folder, and every page that says what a partner has says so. Empty Ms. Dustdevil's storeroom afterwards: the old folder lies
  there until then. He also finds older folders with keys, of a Kopia you moved or removed, and names them for a USB disk of plain files too.
  *Back into a plain folder…* in the same row is the way back; its dialog says that the keys travel again.
  «Found no keys that leave unencrypted» means: he looked up to four folders deep in the shares that leave, the share included, by the files'
  names. The folder Kopia's container uses he knows at any depth. He looks in the background: at most once a day by himself, after a backup,
  when something in the setup or its datasets changed, and when you open the setup. The label's hint says when. A share too big to look through in two minutes waits for the next day.
  While a pool sleeps or Docker is off he says «not known» instead. Kopia in a Compose stack that is down still counts as set up. If a partner already had the keys, first let a backup
  arrive there without them. Then he tells you to change both and to have the old copies deleted. A password typed into Kopia's template, its compose file or the stack's `.env` goes along with the backup place.
  On a new server you need both from your own notes; no backup brings them back.

**Bringing it back:** Mr. Restori's *At <partner>* pulls a copy into a new dataset beside the original.
After a loss here the next backup may send a share whole again. What the partner had before then lies there as an **earlier copy**:
he lists it under the newer one, with its date, and brings it back like any other. *Swap it in…* makes it the share again; the next
backup then sends the share whole once more. Is it all the partner has, he says «only an earlier copy», with its date. It stays
until somebody at the partner lets it go, and it counts towards the quota. The office at the partner must be 2.0.2 or newer to name them.
Every state says what it lacks: a folder that was a dataset of its own then never went to the partner.

**When a server is gone:** the new one asks at its Team Lead (*Start from a partner's copy…*).
The partner answers with a **restore ticket**: a door for seven days that only hands over those copies.
When that door closes earlier (the two were paired anew, say), Mr. Restori says that the handover has ended and points to the living pairing.

**At the receiver:**

- *Change the quota…* in the pair's ⋯ menu.
- When the partner sends a unit whole again, the door keeps the copy before aside. *Let go…* removes those, for good. Ask over there
  first: after a loss it can be the last good one. While one is being fetched, or a restore ticket is open, it stays.

An app's folder that is not a dataset of its own goes only inside its share. *Make it a dataset of its own…* in the
setup changes that.

**The USO network (Tailscale), optional.** Two servers behind different routers need a network that reaches both.

- Any network you have works: your LAN, your VPN, your own Tailscale.
- Or *Join the USO network…* under the partner offices. It takes an auth key from whoever runs the offices' tailnet
  (one-off, tagged `tag:uso`; Tailscale's free plan or your own Headscale).
- The office then runs a Tailscale node of its own, apart from everything else on the server.
  Nothing of your router, your own Tailscale, Unraid's network, DNS or firewall changes.
- Then pair as always. In the network both sides give their USO address by themselves.
- *Change the address…* in the pair's ⋯ menu fixes a wrong address without pairing anew.
- *Leave the USO network…*, or removing the plugin, takes all of it away again.

A partner office, from the network to the copies
([BPMN source](diagrams/partner-pairing.bpmn), [German](diagrams/partner-pairing.de.svg)):

<a name="diagram-partner-pairing"><img src="diagrams/partner-pairing.svg" alt="Partner offices: optionally both join the USO network, the Team Leads pair, the receiver sets its rules, Mr. Backupsy&#x27;s level says what goes, every backup sends through the door, the partner keeps by its rules, its Mr. Restori can start from the copies"></a>

<a name="backup-levels"><picture><source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/dropnook/UnraidSecretaryOffice/main/docs/screenshots/levels-dark.png"><img src="https://raw.githubusercontent.com/dropnook/UnraidSecretaryOffice/main/docs/screenshots/levels-light.png" alt="Mr. Backupsy&#x27;s setup: a level switch per VM with five fields — off, local, local + partner, local + offsite, local + partner + offsite; the partner fields grey where a VM has no ZFS dataset of its own"></picture></a>

<a name="caretaker-partner"><picture><source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/dropnook/UnraidSecretaryOffice/main/docs/screenshots/partner-dark.png"><img src="https://raw.githubusercontent.com/dropnook/UnraidSecretaryOffice/main/docs/screenshots/partner-light.png" alt="The Team Lead&#x27;s partner card: what this server sends to the partner and what it keeps of the partner, each with its use and retention; below it the USO network — this server&#x27;s node and its partners in it, direct or relayed"></picture></a>

## Jack Streamer and Ms. Moverelli

Together they keep what you watch next on the fast pool and let the array disks sleep.

### Jack Streamer

He looks after helmi1987's MediaCache for Emby, Jellyfin and Plex, several servers at once.

- **What next:** what each person watches next waits on the pool. Watched files go back by the share's settings.
- **Budget:** his *Set up* takes a budget in GB, the hard cap for everything he lays out. At least 20 GB per person.
- **Never while someone watches:** he never gathers files then.
- **Live:** a bar per person shows what is coming and when it will be there. Below it, who is watching what.
- **Move from every disk at once** (on by default): files move to the pool from every array disk at the same time, one after another per disk.
- *Stop after this file* ends a run gently.
- **Gather** (optional): one disk per film folder, so fewer disks wake.
- **theme.mp3 stays on the pool** (*Moving & Live-Switch*, off by default): a title's theme music then never wakes an array disk.
  Emby and Jellyfin say which titles have one: only those are fetched. Plex names only some; there the first such run
  reads every other title's folder once.
- **Live-Switch — Also fetch what plays right now** (*Moving & Live-Switch*, off by default): a film or episode playing from the array is copied to
  the pool, with what belongs to it and, for a series, the next episodes. Runs and backups that are due wait for it.
    Once per playback: played again later, it is fetched again.
  - *Switch the running playback in Unraid* loads the helper program gdb (the GNU debugger, GPL) from the office's own
    release onto the flash. The player then reads the pool copy and no longer the array – the disks can sleep; it plays
    on without a break. Without it the playback reads the array to its end, and until then the disks can't sleep.
  - *Afterwards put the disk and parity to sleep* (under the switch, on by default): once everything is fetched and the
    playback reads the pool, he spins down the disks he read from and parity (with *reconstruct write* also the other data
    disks his fetch woke), as Unraid's spin-down button does – only
    when they stayed still for 30 seconds in a row (he waits up to 3 minutes for that), no file on them is open, no other playback reads them, nothing else runs (a
    backup, a run, the mover, a parity check) and their spin-down delay isn't *Never*. His list says what he did.
  - Before the download he checks the flash's free space. *Remove gdb from the flash* takes it off again while the
    switch is off.
- *Check the structure…* lists films and series that don't lie in a folder of their own. It moves nothing.

**Under Ms. Moverelli's eye:** he is an intern.

- He runs for real only once she is set up and Unraid's own mover schedule is *Disabled*. Until then: dry runs.
- His list of what stays on the pool comes only from a real run. Until then she leaves his shares alone.
- The mover starting during his run stops it after the current file.

<a name="jack-live"><picture><source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/dropnook/UnraidSecretaryOffice/main/docs/screenshots/jack-live-dark.png"><img src="https://raw.githubusercontent.com/dropnook/UnraidSecretaryOffice/main/docs/screenshots/jack-live-light.png" alt="Jack Streamer live: he gets ready for each person what they watch next"></picture></a>

### Ms. Moverelli

She completes Unraid's mover with helmi1987's Smart Mover around **one limit X** for the pool.

- Above X she moves the oldest files of the cache shares to the array or a secondary pool, until the pool sits at X.
  On ZFS the whole pool counts.
- Jack Streamer's GB come first. appdata and the like never move. Episodes not yet watched never go back and forth.
- What is older than the age you set she always moves, however full the pool is.
- **By size**, if you like (off at first): a size limit, and an age each for small and for large files, for all shares or
  per share. Exactly on the limit counts as large, a symlink as small. Sizes are decimal, as Unraid shows them. When you
  switch it on, both ages start as the one you had. *Never* beside an age: only the limit X takes these files. Above X she
  then goes by whose turn comes first, and takes those with *never* last. A share with an age of its own keeps that one
  age. Shares whose files come back to the pool have no ages by size.
- **Always leave on the pool:** file endings (`srt, nfo`) and names (`cover.jpg`, `*trailer*`) that stay even when the pool
  is too full. Upper and lower case are alike; `*` stands for anything, `?` for one character (for a comma in a name,
  too). Accents are matched however a Mac or a PC wrote them. Files only: for a folder use *My own lines*. She counts what stays this way and says so when she can't get
  below X because of it. What Jack Streamer fetched himself he still gives back.
- **Jack Streamer's list goes before all of this:** no age, no size and no limit moves what is on it — his films and, with his
  switch *theme.mp3 on the pool*, every `theme.mp3` he collected, however small or old.
- She leaves out what exclude lists name. Unraid's own move program moves the files; she copies nothing herself.
- Beside the file on its way and the last one moved she says why: large or small and after how many days, older than the
  age, or making room.
- She warns when the room is short.

**The joint run** (on her schedule or started by hand): measure, make room, measure again, then Jack Streamer fetches up
to X. Her page draws it live and keeps the last run's picture.

**Unraid's mover:**

- Saving her setup switches Unraid's own mover schedule off, through Unraid's own form. She asks first.
- Letting her go puts it back as it was.
- Mover Tuning must have no schedule of its own. User Scripts and cron lines that call a mover are named, never changed.
- She never runs beside Unraid's mover, one of Jack Streamer's runs or a backup's local part.
- On Unraid 7.4 she shows how far Unraid's own mover is while it runs, with Unraid's *Mover Progress* on.

List, dry run and real run from her page or on her own schedule. She takes over an existing Smart Mover's settings.

<a name="moverelli-live"><picture><source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/dropnook/UnraidSecretaryOffice/main/docs/screenshots/moverelli-live-dark.png"><img src="https://raw.githubusercontent.com/dropnook/UnraidSecretaryOffice/main/docs/screenshots/moverelli-live-light.png" alt="Ms. Moverelli's joint run, live: the pool before and after (forecast), what Jack Streamer laid out and how much of it was watched, the limit, the array beside it"></picture></a>

## The other desks

### Ms. Snapshotini

Every ZFS, btrfs and VM snapshot on the server, in one place.

- Create, rename, hold, and delete with an estimate of the space freed.
- She knows whose a snapshot is. Her own (her schedules', and those made on her page) she deletes several at once, in
  the background — you may close the page. Mr. Backupsy's go one at a time, never his newest and never while a backup
  runs; she doesn't rename or hold them. Other tools' (Sanoid, Syncoid …) and unknown ones go one at a time and keep
  their names.
- A partner office's copies she doesn't rename or hold. She deletes one at a time after you tick it, never the last
  one of a copy, never while a transfer for it runs and never while a restore ticket for that partner is open. The
  newest one goes only from a copy nobody wrote into; the space it held is free at once. After
  the newest one is gone the partner's next transfer is larger — or comes whole anew when the partner no longer has
  the snapshot before it; the old copy is then put aside and takes space as well (an office there older than this
  version can't do that step: its transfers of this copy fail until it is updated). The snapshot a partner's next
  transfer builds on is marked; before it goes she says whether the transfer goes on without it.
- Click a snapshot to unfold it: whose it is, when its schedule removes it, what it contains — and which datasets or
  subvolumes inside aren't in it — with room for a note of your own.
- Before a ZFS rename she unmounts its snapshot mounts. If something still holds one, she says what and leaves the
  name as it is (on Unraid 7.4 a rename then could stop the server).
- Schedules with a simple retention that only ever clears away her own snapshots.
- *Covered?* lists every share and says whether her schedules hold it: all of it, partly (datasets or subvolumes inside
  left out, a disk or pool of it not taken, asleep and never looked at or written to since, or not mounted) or not at all. ✓ only
  when every place has a snapshot of hers. Where nothing is left you could change (the rest lies on disks without
  snapshots, say), it goes as far as it can and is no gap.
  Only her own schedules count. A new schedule offers a good start to pick, and says when the mover takes files
  away from what it snapshots.
- A share that is a plain folder on a ZFS pool (no dataset of its own) is in no snapshot of that share. She says so —
  on the pool's card, in *Covered?* and to the Team Lead — and how Unraid's mover makes it a dataset, where that
  works; else the whole pool goes into a schedule. Not while one of her schedules takes the pool itself: then the
  folder is held.
- Her tour never wakes a disk. *Tour, reading them too* reads sleeping disks as well and says whether they woke.
- Entries a deleted VM leaves in Unraid's snapshot list go into the storeroom once nothing of them is left on disk.
- A snapshot ZFS calls «busy»: she says where it hangs. *Free and delete…* unmounts it there and deletes it;
  the container keeps running.

<a name="snapshot-why"><picture><source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/dropnook/UnraidSecretaryOffice/main/docs/screenshots/snapshot-dark.png"><img src="https://raw.githubusercontent.com/dropnook/UnraidSecretaryOffice/main/docs/screenshots/snapshot-light.png" alt="Ms. Snapshotini: one snapshot in detail, why «used» and «new since» differ"></picture></a>

### The Night Watchman's round

He says how securely the server stands and writes down what is different from normal. He changes nothing himself.

When you hire him he learns what is normal. Then he walks his round every five minutes, office open or not.

**What he notes:**

- A login from a new address, a burst of failed logins. An address you answered for is only counted — until its failures
  are clearly more than on its usual day: over four times as many, and at least 21 in a day. What is usual he measures
  after your answer, over the day that begins with the next failure; far more than what you answered is told then too. After 30 quiet days he forgets it.
- A container with special rights, a new plugin, a change on the flash, a new cron line, a share open to guests
  (*Private* over NFS too, when its rule lets everyone in).
- A program listening on a new port. Unraid's own services he calls by their name, one entry each: NFS, SMB, Telnet, FTP.
  Only when Unraid's setting, the program and the port agree. Telnet or the WebGUI on another port is told again.
  SSH is a way in from outside, told once.
- Far more pulled or written than usual, many files deleted at once, snapshots gone that the office didn't remove.
- A job queued for atd that he doesn't know: one line for its lifetime.
  It goes to the notifications once, when it appears. The line says who queued it, and once the job has left the queue
  it says that too — how it ended atd doesn't tell. «Days past its time» only once it waits past his setting.
  Unraid's own jobs (reload_services after an array start, Unraid Connect's flash backup) are no news.
  A plugin's own job he notes himself. Removed while its job still waits or runs, the plugin leaves that job behind:
  he notes that too, as long as the job is unchanged. It ends with the next reboot.
- The hardware, from what the kernel and Unraid already count (no tool, no disk woken): machine checks, memory errors
  (ECC), PCIe errors, the CPU slowing down for heat, the kernel stumbling, a sensor too warm for hours, read or write
  errors in the log, an SSD's wear and a disk's SMART values growing (one point a day, 90 days). A CPU with a known fault
  and old microcode (Intel's 13th/14th Gen) is advice. What a server doesn't count is «not available», never «0 errors».
- Disks and pools that fail: a disk Unraid can't mount («Unmountable») where something ran before, and a device of a pool that
  failed — also when the pool still calls itself ONLINE —, or that came back to a btrfs pool without what was written meanwhile.
  And a disk Unraid took out of its pool: it does that by itself when one is missing at the array's start, and the pool looks
  healthy after that, without a reserve. When a pool may show an old state, because newer files may lie on a disk that isn't part
  of it right now, he says so and what to leave alone; which disk has the newer files he can't tell. And a disk Unraid shows green
  in a pool's place that isn't part of its file system.
  He says what failed and how much reserve is left, once, and with it a board: what to leave alone now (Unraid's *Format* takes
  all unmountable disks at once), then the next step. A new disk is a quiet line, and a word only after a day. A lost cache or
  spare is a quiet line. He reads no disk for it and repairs nothing. He doesn't look at an internal boot pool, nor at pools
  Unraid doesn't manage.
- Signs in the log: a program ended because the memory was full, a service crashing again and again, a flood of
  connection attempts.
- What runs at the next start (a plugin file nothing installed, `stop`, modprobe.d, the start line, ld.so.preload) and the
  router or DNS suddenly different (the gateway with another MAC).
- Only if you switch on «Known vulnerabilities»: an actively exploited vulnerability that applies to a version running here
  (only when the versions compare cleanly — what can't be compared stands calmly under «Can't be checked for sure», never
  an entry or a notification), a newer Unraid that Unraid's own update check found, software without security updates.
  Here means Unraid, its kernel, PHP and packages, and in containers what the image declares itself (its environment or its version label — the usual home
  server software: databases, web servers, Nextcloud, Immich, Plex, Jellyfin, Home Assistant, Vaultwarden …), and
  Synology DSM in virtual-dsm by the build its storage folder names (read only while its disks are awake). A version
  that is only where the program started (Plex installing another at its start, DSM updating itself) is never called
  affected. For the software he finds in containers he also reads the project's own security advisories on GitHub
  (Vaultwarden, Paperless-ngx, Immich, Jellyfin, Home Assistant, Nextcloud, AdGuard Home, n8n, Valkey, Redis, PHP), only
  those rated «high» or «critical»: one the version here lies in is a hint — «Paperless-ngx 2.1.3 (container paperless):
  3 known serious vulnerabilities, closed from 2.14.7 — update the container» —, never an entry or a notification;
  a list with one bound per release line is read for your line; what the maintainers' words still don't say cleanly
  («All», «TBD», a commit) is asked of the vulnerability's CVE record and the NVD, and only what they can't settle either
  stands under «Can't be checked for sure». One advisory in several containers is one row naming them. A build number shows as a build («Build 90080»), a container's version as he judged it («12.4», not
  the image label's «12.4ubu2604-ls61»).

**How:**

- Each entry names its MITRE ATT&CK technique. The important ones go to Unraid's notifications.
- Where he can't see who did it, he names who likely did, always as a guess.
- Your answers on an entry: *All right, remember this* (or *… this time* for what happens once) — he no longer tells
  it unless it changes; *Something like this is always all right …* — you choose, in whole sentences, what he no longer
  tells; *That was an incident …* — he records it, and the same from the same source is told at once. A line at the
  bottom then says what holds now, with *Undo*.
- An advice keeps *I know, thanks*. Every answer can be taken back: in the setup of its area, an incident in the watch
  book (*Not an incident after all …*).
- While the array is stopped, his night shift keeps watch from RAM and the flash.

**Areas and lights:** his page is a row of 12 tiles — Logins, Accounts and ways in, Containers, Plugins and scripts, The
server, Data, Snapshots and backup, Network, Hardware, Known vulnerabilities, Array, Who woke my disks? — then the
watch book (everything done) and his schedule. One meaning per colour: red — something waits for your answer and is
urgent; yellow — something waits, not urgent; green — all quiet; green with «!» — quiet, with an advice; grey — not
checked (switched off, not there, or he can't reach it now). *Only what waits for you* leaves red and yellow. Nothing
chosen, the page shows every area: a quiet one in a line, one where something waits with its entries. A tile shows what
waits, its advice, and folded what he knows there (*Known: 12 addresses* …); two lines jump to what is always all right
or remembered there (his setup) and to what is done (the watch book); a third, *What he checks here and how he knows*,
opens the page help at that area. There, under *The areas*, each area has its line and, folded, what he looks at, when he
tells you (with a notification or only as an open entry), how often, and an example — its numbers are your settings in
effect; the search finds each one.

**Setup** (his second tab), the same 12 areas: when he tells (its settings — the default is always what he did before —
for the hardware the degrees and hours a sensor may be warm, how many memory or PCIe errors count, an SSD's wear; a
service's crashes an hour; whether out-of-memory, floods and DNS changes are told), *Always all right (n)*,
*Remembered (n)*, and the switch to watch it at all — off only after one clear question naming what you won't see.
*Only what is changed* over the row: the one place to see what he no longer says.
*Re-learn this area…* (at the end of each area) and *Re-learn everything…* (at the top) make what is there now normal and
let him learn what is usual anew (the data flow: its 7 days again) — after one clear question; the area's open entries are
noted as done by it, your answers there go, and with its checkboxes its exceptions and settings too. Nothing is deleted: it
is set aside first and *Bring back…* puts it back within 7 days.

**Always all right:** *Something like this is always all right …* on an entry, or *Add…* in his setup — a net for logins, a container's ports,
a share whose deletions aren't judged, a snapshot series that may be thinned, a router's admin from your net, a sensor
that may get warm up to so many degrees, a service whose crashes you know, a vulnerability that doesn't apply here (a
whole product only with a clear yes), a disk not to judge. What it
names is noted, never told; lifted in his setup, the next round tells what is still different. Never let through: the same
as a serious incident on your list (unless you decided after it), part of a chain forming, and — unless you switch it off —
more than half of a share gone or 200 000 files deleted in one hour. For what an attacker does first he asks more clearly
(two sentences, a button naming it); you decide.

**Containers with a changing name:** some programs make a container with a new name on every run, say
`backup-view-3f9c21-20261230T021500`. For those, name them with the wildcard `*`: `backup-view-*`. On an open entry, under
*Something like this is always all right …*, he suggests one you can change; in his setup, *Add…* takes one by hand. The
`*` stands for any characters, everything else is taken exactly, and at least 5 fixed characters come before the first
one. Before you confirm, he shows which open entries it fits; they are done with it. He remembers the rights you confirm
(privileged, the Docker socket, the server's network and processes, capabilities, devices, the whole server as a folder, open
ports): a matching container with the same or fewer passes in silence, one with more he tells you about — so a stranger's
container with such a name gets nothing but what yours have. Added by hand while no open entry fits, it allows no special
rights yet; confirm them on the first one he tells you about. He doesn't compare the image. Lifted, he tells you about the
containers still there again.

**His history:** what he notes himself (or an exception does) leaves the watch book after a quiet week: 13 months by
month, under the book, loaded when you open it. The book keeps what is open and what you answered.

**The router** (UniFi, MikroTik with RouterOS 7) sends its log to Unraid's syslog server; the Consultant shows how.
He notes new logins, firewall and port-forwarding changes, intrusions, new devices, the log gone silent.
He needs no router password and never talks to the router.

**Why a parity check runs:** each one gets a line with its reason. After an unclean stop the Team Lead says which
time-out to raise. He never starts, pauses or cancels a check.

**What holds the array?** Before you stop the array, his tile says what would hold it up right now:
open files in a share, VMs and their guest agents, containers, mounted snapshots, a *Shutdown time-out* too short.
Read only, no disk wakes up.

**Who woke my disks?** Every wake of an array or pool HDD, and who was waiting for it: a container, a VM, a computer
over SMB or NFS, the mover, a task. Per disk how often today and in 7 days. He never wakes a disk; on a server with
only SSDs and NVMe the tile says there is nothing to watch.

<a name="watchman-book"><picture><source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/dropnook/UnraidSecretaryOffice/main/docs/screenshots/watchman-dark.png"><img src="https://raw.githubusercontent.com/dropnook/UnraidSecretaryOffice/main/docs/screenshots/watchman-light.png" alt="The Night Watchman&#x27;s watch book: what was different from normal"></picture></a>

### Dr. Hippocrash

The disk doctor. The Night Watchman tells you that something failed; Dr. Hippocrash explains it. No file system is repaired, nothing is
formatted and no notification is sent. A disk is only read when you say so, or on the schedule you set. Only one thing is ever written
to a disk, on the operating table and on your click: the partition table from the disk record.

- **Patients:** a card for every array disk, parity disk and pool, its disks under it. Whatever stands out comes first:
  *needs you* (something failed), *stands out* (a counter grew, for example transfer errors: rather the cable than the disk; or the disk
  can't read some places right now), *being built*, *asleep*, *not examined* (it gave no answer), else *nothing stood out*. Never «healthy»: a disk can fail
  without a warning.
- **SMART values** in words: a line for the array, one for each pool and one for the disks without a place (Unraid's unassigned devices: a new disk, a USB disk for a
  backup), a click shows the single disks, and what stands out is open already. The picture before a name shows what kind of disk it is. Temperature, how long a
  hard disk has run or what is left of an SSD, the error counters that matter and whether they grew, the last self-test. An SSD's hours are never shown as its age: some
  don't count their rest. The numbers are the ones Unraid reads anyway; no disk is asked for them. Open a disk for every single value, for
  how large a replacement must be, and for a **self-test**: the disk tests itself, short or thorough, and you can cancel it. If Unraid
  would put the disk to sleep in the middle of it, the page says so first. Some USB cases let no values or tests through.
- **The server:** what it is built of and how fast it all runs: the mainboard with its BIOS and battery, the CPU with its temperature and whether heat ever slowed it down, the
  memory (modules, speed, ECC) with the four steps of a memory test, and each card: which disks hang on it, and whether its slot holds it back. A slot slower than its SSD is no
  fault and isn't counted as one. What stands out: a weak battery and a CPU slowed down for long. Memory or a card that runs below what it reports is said too, with where that may come from, but not counted as a fault: often the CPU can do no more, or the slot is wired that way.
  Only read, from what the server says about itself; no test, no disk is woken. Errors of memory, CPU and cards are the Night Watchman's.
- **What would I lose?** For every disk and pool, the worst case first. A click shows what can happen, one disk failing and then the whole pool, what each would cost and
  what to do. Under it the shares that would be hit, each with its backup: offsite and as of when, at a partner, on USB, or none.
  A snapshot on the same pool is no backup, it goes with the pool. Without a backup set up at Mr. Backupsy's it says «whether backed up, I do not know»,
  never «none» and without a number: other backups aren't known here. The same once you let him go; a copy he made elsewhere until then still counts, with its date.
  Reserve is what is left now, not how the pool was built, and a reserve that needs a disk with errors is none to rely on: then it says
  «I do not know». A share a partner has without some of its datasets is saved only in part, and they are named.
- **In an emergency** a board stands at the top: what to be careful with, what is at stake, the safe next step, and first of all the way to
  Unraid's *Diagnostics*. The words are the same as the Night Watchman's. A pool may show an old state: that is said, never
  which disk has it, and it never goes away by itself.
- **Investigate:** if a disk or a pool can't be mounted, its board has this button. He then reads a few places of that disk, writes nothing, mounts nothing and wakes no other disk, and says what
  it is: an old signature of an earlier file system beside a working XFS, a server that still works with the old partition table, a partition table that is gone or damaged at its
  beginning, a ZFS disk already in use under another name, btrfs where only the log of the last seconds is broken, a damaged file system, a disk that gives no proper answer (cable and power first), or a
  new disk that looks empty. An encrypted disk that is still open while its header is damaged comes first of all: don't restart, copy the files now. With it: whether your files are probably still there, what not to do (Unraid's *Format* button takes all disks at once that can't be mounted), and the next safe step: beside an old signature that is setting the type from «auto» to «xfs» (it writes nothing onto the disk), with a broken btrfs log copying the files before anybody deletes that log. What he judged by is
  folded below it. If the signs aren't clear, or anything speaks against them (a second signature, another type set in Unraid, the disk record, a message of the server), he says that he doesn't know the cause. What he found holds until the array is started anew or a parity check begins or ends; then he has to look again. He repairs nothing. No button where the disk is missing and its content comes from parity: reading it would wake all the others.
- **A dead disk Unraid shows green:** without a free reserve Unraid takes no disk out of service. A disk whose errors keep coming with nothing
  to protect it, or one the server no longer has, is red here, whatever colour it has on the Main page.
- **«That I don't know»:** advice only for situations that were tried on a real server. For everything else: change nothing, save the
  diagnostics, ask in the Unraid forum.
- **The disk record:** which disk belongs in which place, how it is partitioned and the signature its file system is known by. If a partition table is
  wiped or overwritten by mistake, it can be written back, and the files are there again. Dr. Hippocrash does that on the **operating table** (below). The **sheet** has the commands
  for doing it by hand, and for the signature and the header, which only you can write back, tried on real file systems (XFS, btrfs, ZFS and encrypted disks). Download it and keep the file somewhere else than on this server; each block has a
  copy button, also in the downloaded file. Printed, or as a PDF, it has no commands: copied from a PDF they would not be the same any more. A block checks for itself that it has the right disk and ends with `OK` or `STOP`. For parity disks and pools of several
  disks there are no blocks: the sheet says so, with the reason. Every block first looks at what is on the disk today and writes nothing when it finds anything the record doesn't know. An old
  signature of an earlier file system that was there when all was well is in the record too, and one that came later is shown as new. A record from before 2.1.2 may not know such an old one exactly: then the
  page says *examine once while the disk runs*, and download the sheet again after that.
  - **A sheet from 2.1.0 to 2.1.3** has to be replaced: in rare cases its commands make data unreadable, for example if you have moved a partition since. If such a version ran here, the page says so until you press *I know, thanks*: examine, download the new sheet, throw the old one away.
  - It does **not** bring back a disk that was formatted anew, deleted files or a dead disk. For those you need a backup.
  - If a table is gone, or a foreign one stands there that leads to no file system, a board says so, whoever did it: don't restart, format nothing, and then what to do step by step. He finds out himself whether he can operate, and says it at once: then the steps
    end on the operating table. If not, they lead to the sheet or to the Unraid forum; then the sheet too says at that disk: write nothing back, ask in the forum first. A table that is gone or foreign never replaces the good one in the record; the good one and the last five before it are kept.
  - If you divided the disk anew and the new table leads to the same file system, he says nothing and takes the new one over once Unraid has mounted the disk with it. If a partition from the record is missing in it, he names it and the earlier table stays the good one until you press *That was me*. When it leads to *another* file system (formatted anew) he asks too.
  - If a disk in the record can't be mounted, the first step is *Examine now*: that only reads, and it finds out whether the table, the signature or the header is missing.
  - From a disk he has never seen mounted here he takes over neither its table nor its signature, for they may be just what is wrong with it. The record says so.
  - **Header of encrypted disks** (off unless you switch it on): the small area at a disk's start without which it stays shut, even with the right password. A copy belongs to
    the passwords of its day: whoever has the disk, the copy and an old password gets at the data. So it is never on the flash drive nor on the sheet. Switching it off deletes the copies.
  - The page says where the record is and whether your backup has it. Without one set up at Mr. Backupsy's: that this isn't known.
- **The examination** fills the disk record and looks up which shares lie on which disk. It runs when you click *Examine now*, or on a schedule; there is none unless you
  set one. Sleeping disks are left asleep unless you want them woken, disks with a fault are left in peace, and it waits while a backup, a parity check or the mover is
  running. You can cancel it: it stops after the disk it is at, and what was read until then stays. Until the first one, the page doesn't know which shares lie where.
- **Sleeping disks** show what was seen when they were last awake, with the date.
- **The operating table**, the second tab, has one operation: **writing the partition table back** from the disk record. It helps when the table was deleted, damaged or overwritten by a foreign one, and the
  files are still there. It does not help after formatting, against deleted files or a dying disk. Without a case the page says that no disk needs an operation.
  - **The array has to be stopped.** While it runs the page shows the same board as the consulting hours, with the same steps: examine, for another disk may be hit too; copy what matters; download the sheet and the diagnostics, in case the server doesn't come up again; then stop the
    array and come straight back. With the array stopped the office shows nothing else of its desks; the notice at the top leads to the operating table. Whether the array may be started is said in one sentence for all disks: not while another
    one is still ill, for Unraid may rebuild it or offer to format it, and not before he has looked at every one. Of a disk he can't look at he says so, with the reason and how you can tell yourself. An ill disk that is unplugged or has lost its place is named. A disk of the array that you formatted anew yourself is fine: start the array and press *That was me* in the disk record. If the array starts by itself after a restart, the page says where to switch that off.
  - First he looks at the disks (reading only; sleeping ones spin up). For a disk that needs it the page shows its serial number, what stands there today, the good table and where the backup copy goes; *Show details* has the numbers.
    You confirm with the serial number in front of you. No file is touched.
  - Before he writes he saves those places onto the boot drive (`/boot/<place>-…-start.img`, for a GPT also `-end.img`), reads the copy back and checks everything once more: the array, the serial number, the size, that nothing uses the disk, and that the
    file system from the record really is where the table says and fits into the good table's partition: if you made the partition and its file system bigger and he hasn't examined the disk since, the old table would cut it short. He can't see that
    inside an encrypted disk, and says so. Any doubt, and he writes nothing and says why.
  - Afterwards a green card at the top says that the table is back and what comes next: start the array, open a few files, have him examine again, and for an array disk finish with a parity check with *Write corrections to parity* ticked: what replaced or wiped the table went past the parity. He starts none of it himself. Earlier operations are a line each.
  - **Undo** puts back exactly what stood there before, as long as the array wasn't started, the server not restarted and nothing written to the disk since. The copies in `/boot` stay, even when you let him go.
  - If he was interrupted (a power cut), have him look again: the operation can be repeated. If the array was started since, *Examine now* comes before anything else. What stood there first is never overwritten. Copies in `/boot` that his log says nothing about are named on the page.
  - Never: parity disks, pools of several disks, the disk Unraid starts from, a disk he has never seen mounted here, one that was formatted anew, one with errors, and file systems he can't check himself (ext2/3/4, NTFS, exFAT). He says so already while the array runs, with what to do instead: for ext2/3/4 that is the sheet.
- Only what Mr. Backupsy's runs made counts as a backup. Counters are compared with the
  last 30 days, beginning when Dr. Hippocrash is hired.

### Ms. Dustdevil

She knows where everything lies and keeps it in order. She never deletes at once.

- **Storage:** how full every pool, disk and share is, with Unraid's thresholds and each one's history.
  Read only, never waking a sleeping disk.
- **The treemap:** the shares by size. A click opens a share: every folder and file as a rectangle by size,
  coloured by kind or by age. It only shows; nothing can be deleted from it.
- **Scans:** the first click on a share scans it. *Scan all…* does every share and asks first when a disk would wake.
- **Docker's space:** images, volumes and containers are counted only when you click *Ask Docker*: on a server with
  many layers that takes minutes.
- **Clearing away:** unused templates, stacks, appdata folders and Docker's leftovers go into a storeroom first.
  Only images and the build cache go for good: the cache is built anew, and an image from a registry can be downloaded again.
- **Images you built yourself** say *built here, not downloadable*, in the list and before you remove them. When Docker
  doesn't say where an image came from (its containerd store), she says she doesn't know.
- **Docker's build cache:** what `docker build` kept. It can hold the layers of images you deleted, so their space comes
  free in full only once it goes too. Docker clears it in the background. When Docker doesn't answer, she says so.
- **Logos** for containers without a picture.
- **Schedule:** her tour on its own, off until you set it. What sleeps is left out and named.
- **Leave places out:** under the wake switch at the top. Tick shares, pools or the array and she leaves them alone:
  no size measured, no scan, nothing suggested for clearing away, no disk woken for them. What Unraid and ZFS say
  about them still shows, marked «left out (your choice)».

<a name="cleanup-storeroom"><picture><source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/dropnook/UnraidSecretaryOffice/main/docs/screenshots/storeroom-dark.png"><img src="https://raw.githubusercontent.com/dropnook/UnraidSecretaryOffice/main/docs/screenshots/storeroom-light.png" alt="Ms. Dustdevil&#x27;s storeroom: nothing is thrown away at once"></picture></a>

### Ms. Protocolli

She reads every log out loud: Unraid's, the office's, the plugins', every User Script's and container's, the router's.

- **Her tour** counts and groups errors and warnings and watches how full `/var/log` is.
- **Syslog:** Unraid's syslog sorted by the rules from Enhanced Log (disks, network, array, logins …).
  Harmless noise counts neither as an error nor as a warning. *No rule* lists the lines no rule knows.
- **Set up:** rules of your own and texts to hide. A filter can be saved under a name.
- **/var/log:** from 80 % she says which file fills it and who writes it. At 90 % she sends one notification.
- **Schedule:** her tour on its own, off until you set it.

### Fanboy

His fans' biggest fan: he steers the fans on the mainboard's fan connectors by what really gets warm.

- **What the board has:** the outputs Linux can steer, the drivers and the hints. When Linux shows no fan connector,
  *Your fan chip* asks the chip for its name on your click and says which driver or driver plugin it needs. On a
  Gigabyte board, or one that doesn't name its maker, he never asks by himself: *Read the fan chip anyway…* first warns
  that such a read can hang the server, and only your confirmed click reads. When no fan chip driver is loaded at all,
  he says so and shows the way (Dynamix System Temp's *Detect*, the ITE driver plugin, else the BIOS: its fan control
  handed to the system, the headers on PWM, a BIOS update where the fans hang on the embedded controller). Missing
  board sensors or a missing CPU temperature are said the same way, in the first step and the zones' heat sources.
  Another fan control set to an output that isn't there is named, its settings untouched.
- **What he sees in the kernel and on the board:** only where he sees the sign (read only) — the BIOS reserving the fan
  chip (the start option and its risk), a driver loaded without a chip (a newer one by plugin), the read-only nct6683,
  a BMC (the IPMI Tools plugin, its lower thresholds), DDR5's «SPD Write Disable», NVMe behind Intel VMD, the kernel
  locked down (Secure Boot), a header in DC mode whose test wasn't clean; AMD's Tctl and Tdie told apart in the heat
  sources. Each goes into the report too. The hints' *What belongs in the BIOS* holds a short checklist for every board.
  A USB stick (removable, on USB) is never a heat source; a USB hard disk is.
- **Test and assign, output by output:** the output runs at 100 % until you say whether you heard it, then every fan runs
  as before and you enter what it is (a name, its role, where it sits) and save. *Stop the other fans meanwhile* lets
  only that one be heard, the CPU cooler and a pump too.
- **Measure:** each fan of his with speed feedback, from full down to its lowest steady speed, its start from standstill
  and how long that takes. Usually about 4 minutes per fan, at most 18. A fan may stand still only when the measuring saw
  it start again.
- **Zones:** up to 8, each with its fans and its heat sources — disks, SSDs, NVMe, CPU, board, RAM, other, and a graphics
  card whose Linux driver reports a temperature (NVIDIA's own driver doesn't).
  Every kind of heat source in a zone has its own curve: *Quiet*, *Normal*, *Cool* or your own (kept per kind). The zone
  runs at what the most demanding curve asks; the curve alone decides. Disks outside the array and pools count too; a
  sleeping disk is never woken.
- **Heat sources in no zone** (disks, SSDs, NVMe): when one gets warm — its kind's full-speed temperature, Unraid's
  warning for that disk or the drive's own warning, whichever is lowest — every fan he steers runs at least at 60 %, at
  its limit at 100 %, and he tells you. A drive is judged by what it reports itself: an NVMe by its *Composite*
  temperature. Its further sensors (*Sensor 1 … 8*) are shown and count in a zone you put them into, but never speed
  the fans up on their own, are never proposed for a zone and are never the warmest spot.
- **Ignore:** unfold a sensor under *Sensors* (or, for a heat source in no zone, in the zones step) and choose *Ignore*.
  Fanboy keeps reading and showing it, greyed, but it never speeds the fans up, is never proposed for a zone and never
  counts as the warmest spot. One in a zone asks first and leaves that zone; a zone's only heat source can't be ignored.
  *Count again* undoes it, and so does putting it into a zone and saving the zones.
- **How he reacts:** *React slowly* (up a little every 2 s, down only once it is 3 °C cooler and after 30 s) or *React
  quickly* (up at once, down soon).
- **Run-on** (per zone, off by default, 1–20 minutes; offered only where a fan of the zone may stand): it slows nothing
  down. When a fan would stop by your settings, it keeps turning at the level it had just before (at least its lowest
  steady speed) for that many minutes, then stops. A heat source asking for more meanwhile: normal control at once.
  Restarting his steering (stopping or updating the office, a reboot) ends a run-on.
- **Disks on USB** stay heat sources he offers, marked *USB*: probably an external USB disk (found by the port the disk
  hangs on, never by its name).
- **Take over** hands the fans to him. The CPU cooler and pumps stay with the BIOS, unless you give him the cooler at
  your own risk.
- Too warm during a test or the measuring: everything goes back at once. *Start anyway* (a tick) runs the next step
  past that guard; then you keep an eye on the temperatures yourself.
- **Alarms per zone:** a fan of his that stands or a sensor that says nothing: that zone goes to 100 %.
  He also watches the fans he doesn't steer and tells you when one stands while something is warm.
- *Hand back* gives every fan back at once, to the BIOS's automatic or to its value from before. So does his stop.
  A fan that turns clearly slower after he gave it back goes to 100 %, and he tells you.
- **While the array is stopped** he keeps steering: through the stop, while it is stopped, and after a reboot as soon as
  Unraid's management is up (on the same board, Unraid version and kernel — else the BIOS runs the fans until the
  array starts). He never holds up an array stop. Unraid doesn't update the disks' temperatures then, so he takes them
  as unknown: a zone that goes by disks keeps its level for 30 minutes, then its fans' lowest speed, and none of its
  fans stands; zones with live sensors (CPU, NVMe, board) steer as ever. His Dashboard tile shows it, and both the tile and
  the office's «array stopped» notice have *Give the fans back to the BIOS…*; *Take over* on his page gives them
  to him again once the array runs. Stopping, updating
  or removing the office, and shutting the server down, give every fan back.
- **Your own fans:** for the picture, a fan takes the look of its model — models of ten makers in their sizes, with
  colours, blade shape and reverse blade to change; *See all…* shows every one. The air between the blades is light;
  *Air between the blades: Dark* makes it dark for every fan picture in this browser, the Dashboard tile included.
- His own Dashboard tile and a row in the office's Grafana dashboard. The tile comes on with *Speeds* at your first *Take
  over*, unless you chose otherwise before; *Settings* switches it. Its link opens those settings. With *Speeds*, once your fans
  have a look or a name, each zone is a card: up to three of its fans turning (one that stands though it should turn is always
  among them; the card's tooltip names them all), a ring that fills with the zone's level — green up to 50 %, yellow up to 70 %,
  red above — with the speed in its middle, and the warmest source at its foot. 100 % is a level like any other; only the
  alarm's full speed gets a warning sign and a red border. A zone whose heat sources all sleep says *all asleep — no
  temperature* (here and on his page). A click on the tile marks nothing; the keyboard's focus shows in the office's accent.
- Boards that steer their fans over IPMI aren't supported: his page says so and sends a wish with his report.

### The Consultant

He knows the tools the office relies on and installs them with you, a preview first:
Kopia, Fix Common Problems, Files Viewer, Stream Viewer, unbalanced, Node Exporter, Prometheus, Grafana.

- He sets up the Kopia repository if you like and prints a recovery sheet.
  The password is yours to keep — on the sheet or in your password manager; the office stores no copy. The setup ends
  only once you tick that you keep it, and he reminds you until you do. The same for a backup target's repository.
- Guides: ransomware protection with Object Lock, encrypted Kopia to a partner, the router's log into Unraid.

### The search

The magnifier at the top right, or ⌘K / Ctrl+K, finds what you look for and takes you there.

- A desk, a tile, a setting, a step of a setup, a guide — in all five languages, forgiving a typo.
- What the desks know: a share, an app, a VM, a database, an open point, a watch book entry, a partner office.
- It all runs in your browser.

## Install and first steps

You need Unraid **7.3.2 or a newer 7.x**. Nothing else to install.

- Unraid 8 is not supported yet; the plugin refuses to install there.
- Snapshots need ZFS or btrfs. Shares on XFS are backed up without one. Partner offices need ZFS.
- Before you update Unraid, look for an office release that names the new version. Unraid switches off a plugin that
  doesn't, and the scheduled backups stop with it. The Team Lead reminds you.

1. *Apps* (Community Applications): search for *secretary* and install. Or *Plugins → Install Plugin* and paste
   ```
   https://github.com/dropnook/UnraidSecretaryOffice/releases/latest/download/unraid-secretary-office.plg
   ```
2. Open **USO** in Unraid's menu bar. The Team Lead welcomes you and suggests whom to hire.
   The office needs the shares *appdata* and *system*. When they are missing it offers to create them.
3. For backups: Mr. Backupsy → *Set up…*.
   - First the backup place, a share of its own. One click has Unraid create `UnraidSecretaryOffice`, or choose yours.
   - Then the rest: he proposes everything with reasons. Change what you like, *Leave out* declines one (forgotten once that share, app or VM is gone); new things have *No, for good* and *Decide later*. Then *Apply*.
   - Then *Schedule…*. The Team Lead lists what is still missing.

**Around the office:**

- *⋯ → Entry in Unraid* renames the menu entry (USO, the office's word in Unraid's language, Office, or a name of your own of
  up to 15 characters) or moves it under *Settings → User Utilities* or to a header button.
- A tile on Unraid's Dashboard shows the messenger, the Team Lead's open points, the last and next backup.
- The green dot beside *⋯*: the messenger (the office's agent) checked in within the last 70 seconds.

<a name="backup-apply"><picture><source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/dropnook/UnraidSecretaryOffice/main/docs/screenshots/backup-setup-dark.png"><img src="https://raw.githubusercontent.com/dropnook/UnraidSecretaryOffice/main/docs/screenshots/backup-setup-light.png" alt="Mr. Backupsy&#x27;s setup: «Apply the settings?» — each change with his proposals marked, what is new on the server, what goes to which partner"></picture></a>

## Updates and removal

**Updating** works like any plugin, under *Plugins*. The Team Lead says when a new version is out.

- While a backup, restore, drill, or Jack Streamer's or Ms. Moverelli's run is going on, the update refuses.
- Your data stays and is brought up to date at the first start. What is rewritten is put aside.
- A page left open offers to reload.

**Removing** (*Plugins → Remove*, refused the same way) leaves nothing of the office behind.

- The code, its schedules and the jobs still waiting, its settings on the flash, its data folder in appdata and what it
  kept in RAM go. A new install starts fresh, without old jobs.
- In the data folder only what is the office's goes; anything else in it stays, and the last lines name it.
- What an interrupted move left in a share goes too (a copy before it was sure, a film on both sides of the pool and the
  array); anything unclear stays, named in the last lines. Files the office moved stay where they are.
- Ms. Dustdevil's storerooms and Mr. Restori's set-aside folders are deleted for good — on Unraid's own disks and pools,
  the flash and libvirt; a put-away dataset with its snapshots. One that may be a copy (a replica, a folder copied from
  another share) or that no record of the office's names stays; the last lines name it. Never on an Unassigned Devices
  pool.
- Snapshots the office held are released: they stay, and you can delete them.
- A sleeping disk may wake once for this — the remove is your one click.
- Partnerships end; pair again after a new install.
- The connections the office made for its backup targets in the Kopia container go, with the passwords Kopia kept beside
  them and their caches. What is on a target's disk or in its repository is not touched: to read it again you need its
  password — from your recovery sheet or your password manager.
- These stay: your snapshots and your backup copies (the backup place, Kopia offsite, partner copies), and the pictures
  uploaded for containers. The share `UnraidSecretaryOffice` stays while something is in it, and goes when it is empty.
- Unraid's own mover schedule stays off if it is off; the last lines say so and where to switch it on.

## What it keeps where

| What | Where |
|---|---|
| Settings, state and logs of every desk, the backup engine's settings | the data folder, `appdata/UnraidSecretaryOffice/data` |
| Mr. Backupsy's packages (templates, compose files, dumps, VM configurations) | the backup place, by default the share `UnraidSecretaryOffice`; their history in its snapshots |
| The plugin package, where the data folder is, the schedules, partner keys, container pictures | the flash, `/boot/config/plugins/unraid-secretary-office/` |
| The code, the messenger's sign of life, snapshots mounted during a run, the numbers for Prometheus | RAM, so a pool of hard disks can sleep |

**Nothing leaves the server** unless you set it up: offsite to your storage, partner offices to the partner.

- The office asks GitHub once a day for a new version and checks logo addresses for containers without a picture.
- Only if you switch on the Night Watchman's «Known vulnerabilities» (off until you do): once a day public lists —
  cisa.gov (actively exploited vulnerabilities), raw.githubusercontent.com (the CVE records of those), endoflife.date
  (which release lines still get fixes). Every office asks the same; nothing of your server goes along. Unraid's own
  servers are never asked: of Unraid's releases the office says only what Unraid's own update check last found
  (*Tools → Update OS*), and whether a version still gets security updates isn't checked. Then services.nvd.nist.gov (NIST's NVD), only for the vulnerabilities that
  concern a program here and that the CVE record can't settle: the request names the CVE id and nothing else, at most 40
  a day, one every 6.5 seconds (NVD's limit without a key). This product uses the NVD API but is not endorsed or certified
  by the NVD. And api.github.com, only for the programs found in a container here that publish their advisories there:
  the request names the project and nothing else, at most three pages of 100 a program and day — and together with the
  CVE records at most 50 requests to GitHub an hour (GitHub's limit without a key is 60); GitHub's «slow down» ends them for the day. Your router counts too, passively: MikroTik RouterOS and the UniFi Network Application by the version their
  own log says (or a UniFi container's image) — the office never logs into a router; without a version it says so.
- It sends a report only when you send one. No telemetry.
- The desks never wake a sleeping disk unless you ask. The scheduled backup does, unless you leave sleeping pools out.

<a name="cleanup-where"><picture><source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/dropnook/UnraidSecretaryOffice/main/docs/screenshots/cleanup-where-dark.png"><img src="https://raw.githubusercontent.com/dropnook/UnraidSecretaryOffice/main/docs/screenshots/cleanup-where-light.png" alt="Ms. Dustdevil&#x27;s «Where is what»: the places that matter and how they are protected"></picture></a>

## Languages and themes

The office speaks English, German, Italian, French and Spanish.

- It takes your browser's language; *⋯ → Language* picks another one.
- Where it says what to click in Unraid, Unraid's labels read as Unraid shows them.
- It takes Unraid's theme. *Auto · Dark · Light* and the text size *A · A · A* at the reception change it in your
  browser only.

## Security

Only who is logged in to Unraid gets in. What the office adds are previews and confirmations against mistakes.

- Whoever is logged in to Unraid is root anyway, so there is no PIN. Keep Unraid logged in only where you trust it.
- The page only shows. The messenger does the work on the host, each action checked against a fresh look.
- What is tidied up or replaced is put aside first, never deleted at once.
- Secrets stay put: Kopia's keys go through RAM only, the media servers' API keys never reach the page.
- A partner office gets a door, not a login: a key that can only hand over its copies, fetch them back and ask how
  the office is. No shell, no path, nothing deleted.
- Bringing something back from a partner's copy trusts that partner like your own backup.
  Mr. Restori checks a VM's configuration from a copy and starts nothing. Look at templates from a copy before you
  start them.

What was checked and what is still open: [HARDENING.md](../HARDENING.md).

## Notifications

What needs you while the office is closed goes to Unraid's notifications, as *Unraid Secretary Office*.

- A backup that failed or had warnings. Its first line names them, errors first.
- A drill that couldn't prove a restore, a schedule's problem.
- A new point on the Team Lead's list after half an hour.
- The Night Watchman's new entries, a parity check after an unclean stop.
- Fanboy's alarms: a fan that stands, a silent sensor, the fan chip gone.
- The messenger silent for ten minutes.

They come in the language you last used the office in.

**The Team Lead's notification centre** is the one place for the office's own notifications.
Unraid's own and other plugins' stay as they are.

- **Alerts** (something at risk right now) always go out at once.
- **Per colleague:** *Everything*, *Warnings and alerts* or *Alerts only*; successes or not; *right away* or in a
  daily summary at a time you choose.
- *Quiet hours* and *Silent until…* hold everything but alerts and send one summary when they end.
- An optional daily «All quiet» when nothing went out for a day.
- **The flood guard:** the same notification goes out once until it is resolved, or 20 hours later.
  More than 5 from one colleague or 20 from the office in an hour wait for a summary.
- *Send a test notification…* shows where Unraid sends each level. The history keeps 30 days.

## Monitoring

With Node Exporter, Prometheus and Grafana (the Consultant sets them up with you), the office's own numbers go there
too, with a ready Grafana dashboard: [DEVELOPMENT.md](DEVELOPMENT.md#monitoring).
How it works inside, adding a desk or a language, tests and releases: the same document.

## Support

The office is free and complete. Nothing is locked.

- If it is useful to you, a tip is welcome: the Team Lead's *☕ Tips & pay rise* opens the
  [tip page](https://tip.uso.dropnook.app/) with your anonymous USO ID.
- After the tip the office fetches your supporter key by itself (or paste it under *Enter key…*).
- The key unlocks nothing. It stops the reminders and shows a thank-you on the Team Lead's plate:
  ☕ a coffee, ☕☕ a round, 🍰 a cake, 🥂 a pay rise.
- A share goes to helmi1987. What exceeds our costs goes to animal shelters.
- Questions and bugs: the
  [Unraid forum thread](https://forums.unraid.net/topic/201085-plugin-unraid-secretary-office-uso-backups-restore-snapshots-media-cache-for-embyjellyfinplex-smart-mover-security-watch-and-more/),
  [GitHub issues](https://github.com/dropnook/UnraidSecretaryOffice/issues), or from inside the office (below).

## Reporting a problem or a wish

No GitHub account needed: *⋯ → Report a problem or a wish…* on any page.

1. Say what it is (a problem, a wish or a question), which desk, a title and a few words.
2. *Show what will be sent…* lists every part. Names, paths, addresses and keys are cleaned out.
3. Untick what you'd rather keep. Up to three pictures can go along, redrawn without metadata.
4. Nothing leaves the server before you click *Send*.

It goes into the makers' private inbox on GitHub. *Your reports* shows where each one stands. 5 reports a day.
When the makers answer, make a report a public issue or mark it done, the Team Lead tells you in Unraid's notifications
(the office looks about every 6 hours, for reports of the last 30 days).

<a name="office-report"><picture><source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/dropnook/UnraidSecretaryOffice/main/docs/screenshots/report-dark.png"><img src="https://raw.githubusercontent.com/dropnook/UnraidSecretaryOffice/main/docs/screenshots/report-light.png" alt="«Your reports»: a wish, built and public as Issue #14"></picture></a>

Thanks to **[helmi1987](https://github.com/helmi1987)** for Jack Streamer's MediaCache and folder consolidation
and for Ms. Moverelli's Smart Mover, and to **dlandon** and **Derek Kaser (EDACerton)** for the syslog rules of
Ms. Protocolli from Enhanced Log — see the [README](../README.md#special-thanks).

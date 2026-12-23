Unraid's own services as a server shows them — taken on a test server (Unraid 7.4.0) on 2026-12-23, addresses changed.
Each state: `ss -H -tlnp`, and per process its program and mount namespace (`readlink /proc/<pid>/exe`, `…/ns/mnt`; the first line: process 1).

* `base` — SMB with WSD, SSH, the WebGUI, the VMs' network, a container on the host's network (node_exporter).
* `nfs` — NFS switched on (Settings → NFS): `rpcinfo` (without -p, else its IPv6 ports are missing) and /proc/fs/nfsd/portlist.
* `ftp` — the FTP server on (the lines of NFS, on at the time, left out); `telnet` — Telnet on. Both are inetd, which always runs.
* `off` — NFS switched off again: rpcbind and rpc.statd stay.

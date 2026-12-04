# Third-party software

Jack Streamer's «live» switch («Laufende Wiedergabe in Unraid umstellen») needs gdb. Unraid doesn't have it, so the office
loads it, but only after you switch that setting on. It downloads unchanged Slackware packages from the assets of the office's own
GitHub release (`https://github.com/dropnook/UnraidSecretaryOffice/releases/download/v<version>/`). Before it keeps a
package, it checks the SHA-256 listed below (`JACK_GDB_PKGS` in `agent/desks/jack-gdb.php`). It never installs them
into Unraid's system: they are unpacked into RAM only (`/usr/local/lib/unraid-secretary-office/gdb`). Every release
also carries their source code and build scripts as assets (`JACK_GDB_SOURCES`), next to the packages.

The office uses these programs; it doesn't change them. Neither project endorses Unraid Secretary Office.

## The packages (Slackware64-current, unchanged)

Fetched from <https://slackware.uk/cumulative/slackware64-current/slackware64/d/>:

| Asset | Bytes | SHA-256 |
|---|---|---|
| `gdb-18.1-x86_64-1.txz` | 4897492 | `001b34ee5577980520defd2516f6a3881b748262b43309d4b1737a05053e481f` |
| `python3-3.12.16-x86_64-1.txz` | 25967096 | `0edd821a23ad15fb6352b10d4cdb81b699bdd01dd0656f4c91321e0af012c1ba` |

Of the Python package the office unpacks only `libpython3.12.so.1.0`, because Slackware's gdb is linked against it.

## Their sources (the Slackware source tree the packages were built from, BUILD 1)

| Asset | Bytes | SHA-256 | From |
|---|---|---|---|
| `gdb-18.1.tar.xz` | 22158720 | `cd9fc3fe2b47743840e42c1592d3d87f8302eb18639c0b8b4ba0898002e2348f` | <https://slackware.uk/slackware/slackware64-current/source/d/gdb/> |
| `gdb.SlackBuild` | 4586 | `c7134e325fc34825d669dcf3849319d674f121ab65a27776071ebe7b4a731d15` | same folder |
| `Python-3.12.16.tar.xz` | 20839652 | `b5796915dc45ff745cfb4e990a7e7c93d6f546328a102ce31448d69ebc37575c` | <https://slackware.uk/slackware/slackware64-current/source/d/python3/> |
| `python3.SlackBuild` | 6022 | `2896e8f66b6f0bdfaf0600818736fca9f96e36b965ada55361e4fc44f1d2165f` | same folder |

## Licences

- **GDB, the GNU Project Debugger**: Copyright © Free Software Foundation, Inc. Licensed under the GNU General Public License,
  version 3 or later (GPL-3.0-or-later). The full text is `COPYING3` in `gdb-18.1.tar.xz`, and also at
  <https://www.gnu.org/licenses/gpl-3.0.html>. The source code for the exact binary the office loads is the
  `gdb-18.1.tar.xz` + `gdb.SlackBuild` asset of the same release.
- **Python 3.12** (`libpython3.12.so.1.0`): Copyright (c) 2001, 2002, 2003, 2004, 2005, 2006, 2007, 2008, 2009, 2010,
  2011, 2012, 2013, 2014, 2015, 2016, 2017, 2018, 2019, 2020, 2021, 2022, 2023 Python Software Foundation; All Rights Reserved. Licensed
  under the Python Software Foundation License Version 2 (PSF-2.0). The full text, with the history of the
  software, is `LICENSE` in `Python-3.12.16.tar.xz`, and also at <https://docs.python.org/3.12/license.html>.
- **The SlackBuild scripts**: Copyright Patrick J. Volkerding, Sebeka, MN, USA (and Audrius Kažukauskas for
  python3.SlackBuild), redistribution permitted under the terms at the head of each file.

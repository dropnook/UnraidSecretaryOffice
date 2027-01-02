<?php
declare(strict_types=1);

/*
 * Dr. Hippocrash says ONE thing about a disk, wherever he is asked: the reception, the consulting hours, the disk record, the sheet, the operating table, the notice above every page — with the array running and stopped. Here every state a partition table can be in is made on
 * the bench's disks (tests/hippoop-tests.php), the agent looks, and the page's own code (desk.js, under node, with a stand-in for core.js that hands back the keys of its sentences) shows it at every place. What each place advises is then
 * compared with the table below, and no two of them may contradict each other.
 */

/** What a sentence or a button advises, by its key. One that stands neither here nor in HIPPO_QUIET turns the test red: whoever writes a new one says here what it advises */
const HIPPO_SAYS = [
    'board.stay' => 'no-restart', 'board.stay_op' => 'no-restart', 'board.lag' => 'restart', 'board.lag_later' => 'no-restart', 'op.next.restart' => 'restart', 'op.undone_reboot' => 'restart', 'still_restart' => 'restart',
    'board.back_op' => 'operate', 'op.to' => 'operate', 'op.go' => 'operate', 'file.todo.operate' => 'operate', 'sheet.op' => 'operate', 'op.next.first' => 'this-first',
    'board.back' => 'sheet', 'op.by_sheet' => 'sheet', 'file.todo.sheet' => 'sheet',
    'board.ask' => 'forum', 'op.by_forum' => 'forum', 'file.todo.forum' => 'forum', 'op.next.ask' => 'forum', 'op.next.ask_own' => 'forum-unless-mine', 'op.next.new' => 'forum', 'sheet.ask' => 'forum',
    'op.next.start' => 'start', 'op.next.pools' => 'never-format', 'op.next.absent' => 'connect-first', 'op.next.swapped' => 'would-overwrite', 'op.next.swapped_pool' => 'would-overwrite', 'op.next.empties' => 'this-is-what-it-does', 'op.next.emulated' => 'this-is-what-it-does', 'op.next.rebuilds' => 'this-is-what-it-does', 'op.next.wanted' => 'start-if-meant', 'op.next.main' => 'read-main-first', 'op.next.later' => 'no-restart', 'op.undone_later' => 'no-restart', 'op.next.unknown' => 'ask-first', 'op.next.else_parity' => 'start-without-it', 'op.next.else_meant' => 'start-if-replaced', 'op.next.else_files' => 'read-on-main', 'op.next.else_read' => 'read-on-main', 'op.next.else_stuck' => 'forum-when-stuck', 'board.lag_stuck' => 'forum-when-stuck', 'op.silent' => 'no-start', 'still_look' => 'nobody-looked', 'op.next.missing' => 'no-start', 'op.next.wait' => 'no-start', 'op.next.settle' => 'no-start', 'bubble.table_works' => 'no-start', 'still_works' => 'no-start', 'op.wait_long' => 'diagnostics-then-restart', 'op.next.unsure' => 'you-decide', 'op.next.start_none' => 'start-with-care', 'still_waits' => 'not-yet', 'still_unsure' => 'read-first',
    'op.next.files' => 'open-files', 'op.next.examine' => 'examine', 'op.next.parity' => 'parity', 'op.next.parity_runs' => 'let-it-run', 'board.exam_more' => 'examine', 'board.exam_first' => 'examine', 'board.exam_ask' => 'examine-first', 'op.bad_runs' => 'examine-first', 'file.todo.examine' => 'examine-first', 'bubble.table_exam' => 'examine-first',
    'file.todo.wait' => 'wait', 'op.no.placed' => 'wait', 'op.broken' => 'look-again', 'op.half' => 'again-or-undo', 'op.undo_half' => 'forum', 'op.astray_do' => 'forum', 'op.broken_undo' => 'look-again', 'op.look_first' => 'look', 'op.next.look' => 'look', 'file.mine' => 'that-was-me', 'op.copy' => 'no-hurry',
    'bubble.table_case' => 'can-help', 'bubble.table_ready' => 'can-help', 'bubble.table_cant' => 'cannot-help', 'bubble.table' => 'nobody', 'op.none' => 'none-needed', 'bubble.ok' => 'nobody',
];
/** … never both on one page, nor at two places for the same disk */
const HIPPO_NEVER = [['restart', 'no-restart'], ['start', 'no-start'], ['start', 'this-first'], ['operate', 'forum'], ['operate', 'sheet'], ['sheet', 'forum'], ['start', 'forum'], ['restart', 'operate'], ['restart', 'this-first'], ['that-was-me', 'operate'], ['wait', 'operate'], ['start', 'look-again'], ['start', 'you-decide'], ['start', 'look'],
                     ['examine-first', 'operate'], ['examine-first', 'forum'], ['examine-first', 'sheet'], ['examine-first', 'cannot-help'], ['examine-first', 'can-help'], ['can-help', 'cannot-help'], ['can-help', 'forum'], ['can-help', 'sheet'], ['cannot-help', 'operate'], ['start', 'forum-unless-mine'],
                     ['start', 'not-yet'], ['start', 'read-first'], ['start', 'restart'], ['not-yet', 'start-but-never-format'],
                     ['start', 'start-without-it'], ['start', 'start-if-replaced'], ['start', 'read-on-main'], ['start', 'forum-when-stuck'], ['restart', 'forum-when-stuck'], ['start-without-it', 'this-first'], ['start-if-replaced', 'this-first'], ['start-without-it', 'no-restart'], ['start-if-replaced', 'no-restart'],
                     ['start', 'ask-first'], ['start', 'connect-first'], ['start', 'would-overwrite'], ['start', 'start-if-meant'], ['start', 'read-main-first'], ['start', 'this-is-what-it-does'], ['start', 'no-restart'], ['start-if-meant', 'restart'], ['start-if-meant', 'this-first'], ['start-if-meant', 'not-yet'],
                     ['start-but-never-format', 'no-start'], ['start-but-never-format', 'this-first'], ['start-but-never-format', 'restart'], ['start-with-care', 'no-start'], ['start-with-care', 'this-first'], ['nobody', 'connect-first'], ['nobody', 'would-overwrite'], ['nobody', 'start-if-meant'], ['nobody', 'read-main-first'],
                     ['nobody', 'operate'], ['nobody', 'forum'], ['nobody', 'sheet'], ['nobody', 'this-first'], ['nobody', 'no-start'], ['nobody', 'you-decide'], ['nobody', 'forum-unless-mine'], ['nobody', 'examine-first'], ['nobody', 'again-or-undo'], ['nobody', 'that-was-me'],
                     ['none-needed', 'this-first'], ['none-needed', 'forum'], ['none-needed', 'sheet'], ['none-needed', 'no-start'], ['none-needed', 'you-decide'], ['none-needed', 'look-again'], ['none-needed', 'examine-first']];
/** His sentences that advise nothing about a table, or hold on any day. Ends in a dot: all below it */
const HIPPO_QUIET = [
    'board.hope', 'op.take', 'board.leave', 'board.stake', 'board.step', 'board.diag', 'board.forum', 'board.more', 'board.above', 'board.to_sheet', 'board.format', 'board.safe_op', 'board.sheet', 'board.head', 'board.head_only', 'board.head_calm', 'board.diag_too', 'board.copy', 'board.copy_first', 'board.reads', 'board.wear', 'board.crc', 'board.table_changed', 'board.table_less',
    'op.title', 'op.what', 'op.helps', 'op.helps_gone', 'op.helps_other', 'op.helps_files', 'op.not', 'op.not_format', 'op.not_files', 'op.not_pool', 'op.none_seen', 'op.none_at', 'op.none_yet', 'op.state.', 'op.no.', 'op.no_undo.', 'op.line.', 'op.look', 'op.again', 'op.look_text', 'op.at', 'op.fine', 'op.auto', 'op.rest', 'op.found', 'op.away', 'op.luks',
    'op.today', 'op.today_none', 'op.now_other', 'op.now_torn', 'op.good', 'op.good_is', 'op.exact', 'op.writes', 'op.bytes_start', 'op.bytes_both', 'op.saves', 'op.saves_text', 'op.failed', 'op.failed_undo', 'op.past', 'op.back', 'op.next_title', 'op.tail', 'op.astray', 'op.bad', 'op.undone', 'op.files', 'op.left', 'op.undo', 'op.no_log',
    'op.step.', 'op.wait', 'bubble.table_wait', 'bubble.table_silent', 'bubble.table_looks', 'still_looks', 'board.main', 'file.todo.again', 'bubble.aged', 'bubble.back', 'bubble.look', 'bubble.wait', 'bubble.unseen', 'bubble.new', 'bubble.crc', 'bubble.table_stopped',
    'sheet.show', 'sheet.back', 'sheet.download', 'sheet.keep', 'sheet.title', 'sheet.sub', 'sheet.first', 'sheet.f1', 'sheet.f2', 'sheet.f3', 'sheet.f4', 'sheet.places', 'sheet.only_if', 'sheet.parity', 'sheet.col.', 'sheet.no_fs', 'sheet.unseen', 'sheet.on_paper', 'sheet.how', 'sheet.paste', 'sheet.w1', 'sheet.w2', 'sheet.w3', 'sheet.w4', 'sheet.w5', 'sheet.w5_head',
    'sheet.steps', 'sheet.t1', 'sheet.t2', 'sheet.t3', 'sheet.open', 'sheet.not', 'sheet.not_table', 'sheet.not_marks', 'sheet.limit', 'sheet.do.', 'sheet.should', 'sheet.marks', 'sheet.m0', 'sheet.m1', 'sheet.m2', 'sheet.m3', 'sheet.m4', 'sheet.m5', 'sheet.a1', 'sheet.a2', 'sheet.without', 'sheet.no_pool', 'sheet.no_other', 'sheet.no_moved', 'sheet.no_kind', 'sheet.no_parity', 'sheet.no_way', 'sheet.marked',
];
/** May the array be started: word for word, for a «not» more or less is the whole difference, and no key shows it */
const HIPPO_START = [
    'op.next.start' => [
        'en' => 'You can start the array.',
        'de' => 'Du kannst das Array starten.',
        'it' => 'Puoi avviare l\'array.',
        'fr' => 'Tu peux démarrer l\'array.',
        'es' => 'Puedes iniciar el array.',
    ],
    'op.next.pools' => [
        'en' => ['one' => 'Never press ⟦Format⟧ for this pool: {names}.', 'other' => 'Never press ⟦Format⟧ for these pools: {names}.'],
        'de' => ['one' => 'Drück bei diesem Pool nie auf ⟦Format⟧: {names}.', 'other' => 'Drück bei diesen Pools nie auf ⟦Format⟧: {names}.'],
        'it' => ['one' => 'Per questo pool non premere mai ⟦Format⟧: {names}.', 'other' => 'Per questi pool non premere mai ⟦Format⟧: {names}.'],
        'fr' => ['one' => 'Pour ce pool, ne clique jamais sur ⟦Format⟧ : {names}.', 'other' => 'Pour ces pools, ne clique jamais sur ⟦Format⟧ : {names}.'],
        'es' => ['one' => 'En este pool nunca pulses ⟦Format⟧: {names}.', 'other' => 'En estos pools nunca pulses ⟦Format⟧: {names}.'],
    ],
    'op.next.start_none' => [
        'en' => ['one' => 'I have never examined {names}. If its table is missing, don\'t start the array and ask in the Unraid forum.', 'other' => 'I have never examined {names}. If one of them has no table, don\'t start the array and ask in the Unraid forum.'],
        'de' => ['one' => '{names} habe ich nie untersucht. Fehlt ihr die Tabelle, starte das Array nicht und frag im Unraid-Forum.', 'other' => '{names} habe ich nie untersucht. Fehlt einer davon die Tabelle, starte das Array nicht und frag im Unraid-Forum.'],
        'it' => ['one' => 'Non ho mai controllato {names}. Se gli manca la tabella, non avviare l\'array e chiedi nel forum di Unraid.', 'other' => 'Non ho mai controllato {names}. Se a uno di loro manca la tabella, non avviare l\'array e chiedi nel forum di Unraid.'],
        'fr' => ['one' => 'Je n\'ai jamais examiné {names}. S\'il lui manque la table, ne démarre pas l\'array et demande sur le forum Unraid.', 'other' => 'Je n\'ai jamais examiné {names}. S\'il manque la table à l\'un d\'eux, ne démarre pas l\'array et demande sur le forum Unraid.'],
        'es' => ['one' => 'Nunca he examinado {names}. Si le falta la tabla, no inicies el array y pregunta en el foro de Unraid.', 'other' => 'Nunca he examinado {names}. Si a uno de ellos le falta la tabla, no inicies el array y pregunta en el foro de Unraid.'],
    ],
    'op.next.absent' => [
        'en' => '{name} is missing. Connect it before you start the array.',
        'de' => '{name} fehlt. Schliess sie an, bevor du das Array startest.',
        'it' => '{name} manca. Collegalo prima di avviare l\'array.',
        'fr' => '{name} manque. Branche-le avant de démarrer l\'array.',
        'es' => 'Falta {name}. Conéctalo antes de iniciar el array.',
    ],
    'op.next.swapped' => [
        'en' => 'Another disk is in the place of {name}. If you start the array, Unraid rebuilds onto it, and what is on it is gone.',
        'de' => 'Auf dem Platz von {name} steckt eine andere Disk. Startest du das Array, baut Unraid auf ihr neu auf, und was darauf steht, ist weg.',
        'it' => 'Al posto di {name} c\'è un altro disco. Se avvii l\'array, Unraid lo ricostruisce da capo, e quello che c\'è sopra è perso.',
        'fr' => 'Un autre disque est à la place de {name}. Si tu démarres l\'array, Unraid reconstruit dessus, et ce qui s\'y trouve est perdu.',
        'es' => 'En el lugar de {name} hay otro disco. Si inicias el array, Unraid reconstruye sobre él, y lo que contiene se pierde.',
    ],
    'op.next.swapped_pool' => [
        'en' => 'Another disk is in the place of {name}. If you start the array, Unraid may overwrite it.',
        'de' => 'Auf dem Platz von {name} steckt eine andere Disk. Startest du das Array, kann Unraid sie überschreiben.',
        'it' => 'Al posto di {name} c\'è un altro disco. Se avvii l\'array, Unraid può sovrascriverlo.',
        'fr' => 'Un autre disque est à la place de {name}. Si tu démarres l\'array, Unraid peut l\'écraser.',
        'es' => 'En el lugar de {name} hay otro disco. Si inicias el array, Unraid puede sobrescribirlo.',
    ],
    'op.next.empties' => [
        'en' => 'At the start Unraid empties {names}.',
        'de' => 'Beim Start leert Unraid {names}.',
        'it' => 'All\'avvio Unraid svuota {names}.',
        'fr' => 'Au démarrage, Unraid vide {names}.',
        'es' => 'Al iniciar, Unraid vacía {names}.',
    ],
    'op.next.emulated' => [
        'en' => ['one' => '{names} is out of service: at the start parity steps in.', 'other' => '{names} are out of service: at the start parity steps in.'],
        'de' => ['one' => '{names} ist ausser Betrieb: Beim Start springt die Parität ein.', 'other' => '{names} sind ausser Betrieb: Beim Start springt die Parität ein.'],
        'it' => ['one' => '{names} è fuori servizio: all\'avvio subentra la parità.', 'other' => '{names} sono fuori servizio: all\'avvio subentra la parità.'],
        'fr' => ['one' => '{names} est hors service : au démarrage, la parité prend le relais.', 'other' => '{names} sont hors service : au démarrage, la parité prend le relais.'],
        'es' => ['one' => '{names} está fuera de servicio: al iniciar, la paridad lo sustituye.', 'other' => '{names} están fuera de servicio: al iniciar, la paridad los sustituye.'],
    ],
    'op.next.rebuilds' => [
        'en' => 'At the start Unraid rebuilds {names}.',
        'de' => 'Beim Start baut Unraid {names} wieder auf.',
        'it' => 'All\'avvio Unraid ricostruisce {names}.',
        'fr' => 'Au démarrage, Unraid reconstruit {names}.',
        'es' => 'Al iniciar, Unraid reconstruye {names}.',
    ],
    'op.next.wanted' => [
        'en' => 'If that is what you want, start the array.',
        'de' => 'Ist das so gewollt, starte das Array.',
        'it' => 'Se è quello che vuoi, avvia l\'array.',
        'fr' => 'Si c\'est ce que tu veux, démarre l\'array.',
        'es' => 'Si eso es lo que quieres, inicia el array.',
    ],
    'op.next.main' => [
        'en' => 'On ⟦Main⟧ Unraid says something about the start. Read it first, and only start the array if that is what you want.',
        'de' => 'Unraid meldet auf ⟦Main⟧ etwas zum Start. Lies es zuerst, und starte das Array nur, wenn es so gewollt ist.',
        'it' => 'In ⟦Main⟧ Unraid segnala qualcosa sull\'avvio. Leggilo prima, e avvia l\'array solo se è quello che vuoi.',
        'fr' => 'Sur ⟦Main⟧, Unraid signale quelque chose sur le démarrage. Lis-le d\'abord, et ne démarre l\'array que si c\'est ce que tu veux.',
        'es' => 'En ⟦Main⟧ Unraid avisa de algo sobre el inicio. Léelo primero, e inicia el array solo si es lo que quieres.',
    ],
    'op.next.later' => [
        'en' => 'Don\'t start the array yet and don\'t restart the server: {name} comes first.',
        'de' => 'Starte das Array noch nicht und den Server nicht neu: Zuerst ist {name} dran.',
        'it' => 'Non avviare ancora l\'array e non riavviare il server: prima tocca a {name}.',
        'fr' => 'Ne démarre pas encore l\'array et ne redémarre pas le serveur : {name} passe d\'abord.',
        'es' => 'No inicies todavía el array ni reinicies el servidor: primero va {name}.',
    ],
    'op.next.unknown' => [
        'en' => 'I don\'t know whether you can start the array. Don\'t start it yet and ask in the Unraid forum.',
        'de' => 'Ob du das Array starten kannst, weiss ich nicht. Starte es noch nicht und frag im Unraid-Forum.',
        'it' => 'Non so se puoi avviare l\'array. Non avviarlo ancora e chiedi nel forum di Unraid.',
        'fr' => 'Je ne sais pas si tu peux démarrer l\'array. Ne le démarre pas encore et demande sur le forum Unraid.',
        'es' => 'No sé si puedes iniciar el array. No lo inicies todavía y pregunta en el foro de Unraid.',
    ],
    'op.silent' => [
        'en' => 'I am getting no answer right now. Don\'t start the array yet.',
        'de' => 'Ich bekomme gerade keine Antwort. Starte das Array noch nicht.',
        'it' => 'In questo momento non ricevo risposta. Non avviare ancora l\'array.',
        'fr' => 'Je n\'obtiens pas de réponse en ce moment. Ne démarre pas encore l\'array.',
        'es' => 'Ahora mismo no recibo respuesta. No inicies todavía el array.',
    ],
    'still_look' => [
        'en' => 'Was a disk out for a while, or has somebody worked on one? Let Dr. Hippocrash look first.',
        'de' => 'War eine Disk kurz draussen, oder hat jemand an ihr gearbeitet? Lass zuerst Dr. Hippocrash schauen.',
        'it' => 'Un disco è stato fuori per un po\', o qualcuno ci ha lavorato? Fai guardare prima Dr. Hippocrash.',
        'fr' => 'Un disque a-t-il été sorti un moment, ou quelqu\'un a-t-il travaillé dessus ? Laisse d\'abord regarder Dr. Hippocrash.',
        'es' => '¿Ha estado fuera un disco, o alguien ha trabajado en él? Deja que Dr. Hippocrash mire primero.',
    ],
    'op.next.settle' => [
        'en' => 'One moment, Unraid is reading the disk anew. Don\'t start the array yet.',
        'de' => 'Einen Moment, Unraid liest die Disk neu ein. Starte das Array noch nicht.',
        'it' => 'Un momento, Unraid sta rileggendo il disco. Non avviare ancora l\'array.',
        'fr' => 'Un instant, Unraid relit le disque. Ne démarre pas encore l\'array.',
        'es' => 'Un momento, Unraid está leyendo el disco de nuevo. No inicies todavía el array.',
    ],
    'op.next.else_parity' => [
        'en' => 'If it is broken or left out on purpose, you can start on ⟦Main⟧ all the same: parity stands in for it.',
        'de' => 'Ist sie defekt oder absichtlich draussen, kannst du auf ⟦Main⟧ trotzdem starten: Die Parität springt für sie ein.',
        'it' => 'Se è guasto o lo hai tolto di proposito, puoi avviare lo stesso da ⟦Main⟧: la parità lo sostituisce.',
        'fr' => 'S\'il est en panne ou retiré exprès, tu peux quand même démarrer depuis ⟦Main⟧ : la parité le remplace.',
        'es' => 'Si está averiado o lo has quitado a propósito, puedes iniciar igualmente en ⟦Main⟧: la paridad lo sustituye.',
    ],
    'op.next.else_files' => [
        'en' => 'If it is broken or left out on purpose: without a valid parity its files are missing then. Read on ⟦Main⟧ what Unraid does at the start.',
        'de' => 'Ist sie defekt oder absichtlich draussen: Ohne gültige Parität fehlen ihre Dateien dann. Lies auf ⟦Main⟧, was Unraid beim Start tut.',
        'it' => 'Se è guasto o lo hai tolto di proposito: senza una parità valida mancheranno i suoi file. Leggi in ⟦Main⟧ che cosa fa Unraid all\'avvio.',
        'fr' => 'S\'il est en panne ou retiré exprès : sans parité valide, ses fichiers manqueront. Lis sur ⟦Main⟧ ce que fait Unraid au démarrage.',
        'es' => 'Si está averiado o lo has quitado a propósito: sin una paridad válida faltarán sus archivos. Lee en ⟦Main⟧ qué hace Unraid al iniciar.',
    ],
    'op.next.else_meant' => [
        'en' => 'If you replaced it on purpose, that is right: start on ⟦Main⟧, and Unraid rebuilds its content on the new one.',
        'de' => 'Hast du sie absichtlich ersetzt, stimmt das so: Starte auf ⟦Main⟧, und Unraid baut ihren Inhalt auf der neuen wieder auf.',
        'it' => 'Se lo hai sostituito di proposito, va bene così: avvia da ⟦Main⟧ e Unraid ricostruisce il suo contenuto su quello nuovo.',
        'fr' => 'Si tu l\'as remplacé exprès, c\'est normal : démarre depuis ⟦Main⟧, et Unraid reconstruit son contenu sur le nouveau.',
        'es' => 'Si lo has sustituido a propósito, es correcto: inicia en ⟦Main⟧ y Unraid reconstruye su contenido en el nuevo.',
    ],
    'op.next.else_read' => [
        'en' => 'If it is broken or not there on purpose, read on ⟦Main⟧ what Unraid does at the start.',
        'de' => 'Ist sie defekt oder absichtlich nicht dort, lies auf ⟦Main⟧, was Unraid beim Start tut.',
        'it' => 'Se è guasto o manca di proposito, leggi in ⟦Main⟧ che cosa fa Unraid all\'avvio.',
        'fr' => 'S\'il est en panne ou absent exprès, lis sur ⟦Main⟧ ce que fait Unraid au démarrage.',
        'es' => 'Si está averiado o no está ahí a propósito, lee en ⟦Main⟧ qué hace Unraid al iniciar.',
    ],
    'op.next.else_stuck' => [
        'en' => 'If that gets you no further, save the diagnostics and ask in the Unraid forum.',
        'de' => 'Kommst du so nicht weiter, sichere die Diagnose und frag im Unraid-Forum.',
        'it' => 'Se così non vai avanti, salva la diagnostica e chiedi nel forum di Unraid.',
        'fr' => 'Si tu n\'avances pas ainsi, enregistre le diagnostic et demande sur le forum Unraid.',
        'es' => 'Si así no avanzas, guarda el diagnóstico y pregunta en el foro de Unraid.',
    ],
    'board.lag_stuck' => [
        'en' => 'If that gets you no further, save the diagnostics and ask in the Unraid forum.',
        'de' => 'Kommst du so nicht weiter, sichere die Diagnose und frag im Unraid-Forum.',
        'it' => 'Se così non vai avanti, salva la diagnostica e chiedi nel forum di Unraid.',
        'fr' => 'Si tu n\'avances pas ainsi, enregistre le diagnostic et demande sur le forum Unraid.',
        'es' => 'Si así no avanzas, guarda el diagnóstico y pregunta en el foro de Unraid.',
    ],
    'op.next.wait' => [
        'en' => 'Don\'t start the array yet: I am not done.',
        'de' => 'Starte das Array noch nicht: Ich bin noch nicht fertig.',
        'it' => 'Non avviare ancora l\'array: non ho ancora finito.',
        'fr' => 'Ne démarre pas encore l\'array : je n\'ai pas fini.',
        'es' => 'No inicies todavía el array: aún no he terminado.',
    ],
    'op.next.look' => [
        'en' => 'Let me look at your disks first, and don\'t start the array yet.',
        'de' => 'Lass mich zuerst deine Disks anschauen, und starte das Array noch nicht.',
        'it' => 'Prima fammi guardare i tuoi dischi, e non avviare ancora l\'array.',
        'fr' => 'Laisse-moi d\'abord regarder tes disques, et ne démarre pas encore l\'array.',
        'es' => 'Déjame mirar primero tus discos, y no inicies todavía el array.',
    ],
    'op.next.missing' => [
        'en' => 'Don\'t start the array yet: {name} is missing or has no place, and its table was not in order. Connect it, give it its old place and let me look again.',
        'de' => 'Starte das Array noch nicht: {name} fehlt oder hat keinen Platz, und ihre Tabelle war nicht in Ordnung. Schliess sie an, gib ihr ihren alten Platz und lass mich nochmals schauen.',
        'it' => 'Non avviare ancora l\'array: {name} manca o non ha un posto, e la sua tabella non era a posto. Collegalo, ridagli il suo vecchio posto e fammi guardare di nuovo.',
        'fr' => 'Ne démarre pas encore l\'array : {name} manque ou n\'a pas de place, et sa table n\'était pas en ordre. Branche-le, redonne-lui son ancienne place et laisse-moi regarder à nouveau.',
        'es' => 'No inicies todavía el array: {name} falta o no tiene lugar, y su tabla no estaba bien. Conéctalo, devuélvele su antiguo lugar y déjame mirar otra vez.',
    ],
    'op.next.first' => [
        'en' => 'Don\'t start the array yet: {name} comes first.',
        'de' => 'Starte das Array noch nicht: Zuerst ist {name} dran.',
        'it' => 'Non avviare ancora l\'array: prima tocca a {name}.',
        'fr' => 'Ne démarre pas encore l\'array : {name} passe d\'abord.',
        'es' => 'No inicies todavía el array: primero va {name}.',
    ],
    'op.next.ask' => [
        'en' => 'Don\'t start the array: I can\'t help with {name}. Ask in the Unraid forum first.',
        'de' => 'Starte das Array nicht: Bei {name} kann ich nicht helfen. Frag zuerst im Unraid-Forum.',
        'it' => 'Non avviare l\'array: con {name} non posso aiutare. Chiedi prima nel forum di Unraid.',
        'fr' => 'Ne démarre pas l\'array : pour {name}, je ne peux pas aider. Demande d\'abord sur le forum Unraid.',
        'es' => 'No inicies el array: con {name} no puedo ayudar. Pregunta primero en el foro de Unraid.',
    ],
    'op.next.ask_own' => [
        'en' => 'Don\'t start the array: what is on {name} today isn\'t what the record says. Ask in the Unraid forum first. Only if you formatted it yourself is that fine: then start the array and press «{ok}» in the disk record.',
        'de' => 'Starte das Array nicht: Auf {name} steht heute etwas anderes als in der Akte. Frag zuerst im Unraid-Forum. Nur wenn du sie selbst neu formatiert hast, ist das in Ordnung: Dann starte das Array und drück in der Disk-Akte «{ok}».',
        'it' => 'Non avviare l\'array: su {name} oggi c\'è qualcosa di diverso da quanto dice la scheda. Chiedi prima nel forum di Unraid. Va bene solo se l\'hai formattato tu: allora avvia l\'array e premi «{ok}» nella scheda dei dischi.',
        'fr' => 'Ne démarre pas l\'array : sur {name}, il y a aujourd\'hui autre chose que dans la fiche. Demande d\'abord sur le forum Unraid. C\'est normal seulement si tu l\'as formaté toi-même : démarre alors l\'array et clique sur «{ok}» dans la fiche des disques.',
        'es' => 'No inicies el array: en {name} hay hoy algo distinto de lo que dice la ficha. Pregunta primero en el foro de Unraid. Solo si lo formateaste tú está bien: entonces inicia el array y pulsa «{ok}» en la ficha de los discos.',
    ],
    'op.next.new' => [
        'en' => 'Don\'t start the array: Unraid takes {name} for a new disk and empties it at the start. Ask in the Unraid forum first.',
        'de' => 'Starte das Array nicht: Unraid hält {name} für eine neue Disk und leert sie beim Start. Frag zuerst im Unraid-Forum.',
        'it' => 'Non avviare l\'array: Unraid considera {name} un disco nuovo e lo svuota all\'avvio. Chiedi prima nel forum di Unraid.',
        'fr' => 'Ne démarre pas l\'array : Unraid prend {name} pour un nouveau disque et le vide au démarrage. Demande d\'abord sur le forum Unraid.',
        'es' => 'No inicies el array: Unraid toma {name} por un disco nuevo y lo vacía al iniciar. Pregunta primero en el foro de Unraid.',
    ],
    'op.next.unsure' => [
        'en' => 'I don\'t know whether the table of {name} is in order, the reason is below. Only start the array if the disk ran normally last time and nobody has changed anything on it since. If it then says «Unmountable», format nothing.',
        'de' => 'Ob die Tabelle von {name} in Ordnung ist, weiss ich nicht, der Grund steht unten. Starte das Array nur, wenn die Disk zuletzt normal lief und seither niemand etwas an ihr geändert hat. Steht danach «Unmountable» bei ihr, formatiere nichts.',
        'it' => 'Non so se la tabella di {name} è a posto, il motivo è scritto sotto. Avvia l\'array solo se l\'ultima volta il disco funzionava normalmente e da allora nessuno ha cambiato nulla. Se poi compare «Unmountable», non formattare nulla.',
        'fr' => 'Je ne sais pas si la table de {name} est en ordre, la raison est plus bas. Ne démarre l\'array que si le disque marchait normalement la dernière fois et que personne n\'y a rien changé depuis. S\'il affiche ensuite «Unmountable», ne formate rien.',
        'es' => 'No sé si la tabla de {name} está bien, el motivo está abajo. Inicia el array solo si el disco funcionaba con normalidad la última vez y nadie ha cambiado nada en él desde entonces. Si después pone «Unmountable», no formatees nada.',
    ],
    'op.next.restart' => [
        'en' => 'Restart the server once: it doesn\'t know the good table yet.',
        'de' => 'Starte den Server einmal neu: Er kennt die gute Tabelle noch nicht.',
        'it' => 'Riavvia una volta il server: non conosce ancora la tabella buona.',
        'fr' => 'Redémarre le serveur une fois : il ne connaît pas encore la bonne table.',
        'es' => 'Reinicia el servidor una vez: todavía no conoce la tabla buena.',
    ],
    'still_waits' => [
        'en' => 'Don\'t start the array yet: a disk is waiting at Dr. Hippocrash\'s.',
        'de' => 'Starte das Array noch nicht: Bei Dr. Hippocrash wartet eine Disk.',
        'it' => 'Non avviare ancora l\'array: da Dr. Hippocrash aspetta un disco.',
        'fr' => 'Ne démarre pas encore l\'array : un disque attend chez Dr. Hippocrash.',
        'es' => 'No inicies todavía el array: un disco espera en la consulta de Dr. Hippocrash.',
    ],
    'still_restart' => [
        'en' => 'Don\'t start the array yet: the server needs a restart first. Dr. Hippocrash says how.',
        'de' => 'Starte das Array noch nicht: Zuerst braucht der Server einen Neustart. Wie, steht bei Dr. Hippocrash.',
        'it' => 'Non avviare ancora l\'array: prima serve un riavvio del server. Come farlo lo dice Dr. Hippocrash.',
        'fr' => 'Ne démarre pas encore l\'array : il faut d\'abord redémarrer le serveur. Dr. Hippocrash dit comment.',
        'es' => 'No inicies todavía el array: antes hay que reiniciar el servidor. Dr. Hippocrash dice cómo.',
    ],
    'still_unsure' => [
        'en' => 'Before you start the array, read at Dr. Hippocrash\'s what goes for one of your disks.',
        'de' => 'Lies bei Dr. Hippocrash, was für eine deiner Disks gilt, bevor du das Array startest.',
        'it' => 'Prima di avviare l\'array, leggi da Dr. Hippocrash che cosa vale per uno dei tuoi dischi.',
        'fr' => 'Avant de démarrer l\'array, lis chez Dr. Hippocrash ce qui vaut pour l\'un de tes disques.',
        'es' => 'Antes de iniciar el array, lee en la consulta de Dr. Hippocrash qué vale para uno de tus discos.',
    ],
];

/**
 * The page's code under node: [state => [place => the keys of everything that stands there]]. $lang: its sentences besides, as a reader sees them: [state => [place => [key => sentence]]].
 * `silent`, with the array stopped: the same page after the night shift hasn't answered for a while. A state with `press` => {key, yes, answer, then}: that button is pressed besides, `yes`: and the yes of its dialog, which the agent answers so,
 * and then his state is that one: `pressed`: {ask: the dialog, page, toasts, mood: his picture}
 */
function hippoAdvicePage(string $tmp, array $states, string $lang = ''): array
{
    file_put_contents("$tmp/states.json", json_encode($states));
    file_put_contents("$tmp/page.js", <<<'JS'
const fs = require('fs');
class Node {
  constructor(tag, cls, text) { this.tag = tag; this.tagName = tag.toUpperCase(); this.className = cls || ''; this.children = []; this.dataset = {}; this.style = {}; this.nodeType = 1; this.own = text === undefined || text === null ? '' : String(text);
    this.classList = { add: () => {}, remove: () => {}, toggle: () => {}, contains: () => false }; }
  get childNodes() { return this.children; }
  get textContent() { return this.own + this.children.map((c) => (typeof c === 'string' ? c : c.textContent)).join(' '); }
  set textContent(t) { this.own = String(t); this.children = []; }
  appendChild(c) { this.children.push(c); return c; }
  append(...c) { this.children.push(...c); }
  prepend(...c) { this.children.unshift(...c); }
  replaceChildren(...c) { this.own = ''; this.children = c; }
  setAttribute(k, v) { (this.attrs ||= {})[k] = v; } addEventListener() {} before() {} after() {} remove() {} focus() {} querySelector() { return null; } querySelectorAll() { return []; } closest() { return null; } contains() { return false; } matches() { return false; }
}
const el = (tag, cls, text) => new Node(tag, cls, text);
const words = JSON.parse(fs.readFileSync(process.argv[3], 'utf8'));
const read = process.argv[5] === '1';
const bare = (x) => String(x).replace(/‹[\w.]+›⟪?|⟫/g, '');
const fill = (k, p) => { const t = words[k.replace(/^hippocrash\./, '')]; return bare((typeof t === 'object' && t ? (p && p.n === 1 ? t.one : t.other) : t || '').replace(/\{(\w+)\}/g, (m, x) => (p && p[x] !== undefined ? p[x] : m))); };
const key = (at) => (k, p) => (read ? `‹${at}${k}›⟪${fill(k, p)}⟫` : `‹${at}${k}›${p ? Object.values(p).filter((x) => typeof x === 'string').join(' ') : ''}`);
globalThis.document = { activeElement: null, createElementNS: (ns, tag) => el(tag), createElement: (tag) => el(tag), getElementById: () => el('div') };
globalThis.location = { reload() {} };
globalThis.window = globalThis;
globalThis.getSelection = () => '';
const realTimeout = setTimeout;
let later = [];
globalThis.setTimeout = (f) => { later.push(f); return later.length; };
let skip = 0;
const realNow = Date.now;
Date.now = () => realNow() + skip;
let asked = null, toasts = [], mood = null, given = null;
let desk = null, parts = [], answer = null, stopped = false, hang = false, turns = 0;
/** The buttons and links one can press there */
const acts = (x) => { const l = []; walk(x, (y) => { if (['a', 'button'].includes(y.tag) && !y.disabled) l.push(y.textContent); }); return l; };
const some = (l) => (l || []).join(', ');
const own = {
  el, fmt: new Proxy({}, { get: (t, k) => (x) => `${String(k)}:${x}` }), scope: () => key(''), t: key('office.'), has: (k) => k.replace(/^hippocrash\./, '') in words, sentence: (t) => t, namesSome: some,
  sections: (o) => { parts = o.tiles; const box = el('div'); return { el: box, render() {}, mount() {}, pick() {}, note: () => ({}), active: () => '', places: () => [] }; },
  desk: (d) => { desk = d; }, desks: new Map([['hippocrash', { id: 'hippocrash', hired: true }]]), agent: { running: true }, config: {}, lang: 'en',
  deskHead: (d, o) => { const head = el('div'); head.append(typeof o.bubble === 'string' ? el('p', '', o.bubble) : o.bubble); return { head }; }, sectionHead: (title, text, ...more) => { const s = el('div'); s.append(...more.filter((x) => x && x.nodeType)); return s; }, place: (k, x) => x, pageFrom: (l, s) => s || '', withGreeting: (id, t) => t,
  stillOpen: () => stopped, startedWithoutData: () => false, scheduleTile: () => ({ id: 'schedule' }), loadState: (id, o, took) => (hang ? new Promise(() => {}) : Promise.resolve().then(() => took(answer))), store: () => null, storeJson: () => null, filterBar: () => ({ el: el('div'), read: () => ({}), done() {}, reset() {} }), fits: () => true,
  dialog: (o) => { asked = o; return el('div'); }, toast: (t) => { toasts.push(t); }, setDeskMood: (id, m) => { mood = m; }, errorText: (e) => `‹errors.${e.key}›`, freshState: async () => true, api: { post: async () => given },
  keepInPlace: (x, f) => f(), places() {}, placesFrom() {}, pageHelp: () => el('div'), backupChip: () => el('span'), avatar: () => el('span'), subroute() {}, reveal() {},
};
globalThis.Office = new Proxy(own, { get: (t, k) => (k in t ? t[k] : () => el('div')) });
(0, eval)(fs.readFileSync(process.argv[2], 'utf8'));
const keys = (x) => read ? Object.fromEntries([...String(typeof x === 'string' ? x : x ? x.textContent : '').matchAll(/‹([\w.]+)›⟪([^⟫]*)⟫/g)].map((m) => [m[1].replace(/^office\.hippocrash\./, ''), m[2]])) : [...new Set([...String(typeof x === 'string' ? x : x ? x.textContent : '').matchAll(/‹([\w.]+)›/g)].map((m) => m[1].replace(/^office\.hippocrash\./, '')))].sort();
const walk = (x, f) => { if (x && x.children) { f(x); x.children.forEach((c) => walk(c, f)); } };
const closed = (x) => x.attrs && x.attrs['aria-expanded'] === 'false';
/** A section with every row and card of it open */
const open = (id) => {
  const draw = () => parts.find((x) => x.id === id).section();
  walk(draw(), (x) => { if (x.tag === 'button' && /\bhc-pt\b/.test(x.className) && closed(x)) x.onclick(); });
  const s = draw();
  walk(s, (x) => { if (/\bunfolds\b/.test(x.className)) { let c = false; walk(x, (y) => { c = c || closed(y); }); if (c) x.onclick({ target: x }); } });
  return s;
};
(async () => {
  const out = {};
  const states = JSON.parse(fs.readFileSync(process.argv[4], 'utf8'));
  const pressed = async (name, press, root, more) => {
    if (!press) return;
    const tick = async () => { await null; await new Promise((r) => realTimeout(r, 0)); };
    const all = () => { const x = el('div'); x.append(root, ...(more() === root ? [] : [more()])); return x; };
    let b = null;
    walk(all(), (x) => { if (!b && x.tag === 'button' && !x.disabled && x.textContent.includes(`‹${press.key}›`)) b = x; });
    [asked, toasts, given] = [null, [], press.answer];
    if (b) await b.onclick();
    out[name].pressed = { found: !!b, ask: asked ? keys(asked.body) : null };
    if (press.yes && asked) { await asked.buttons[asked.buttons.length - 1].act(); await tick(); }
    if (press.then) { answer = { ok: true, state: press.then, age: 0 }; const run = later; later = []; run.forEach((f) => f()); await tick(); }
    Object.assign(out[name].pressed, { page: keys(all()), toasts: toasts.flatMap((t) => keys(t)), mood, facts: stopped ? [] : keys(((await desk.reception()).facts || []).join(' ')) });
  };
  for (const [name, state] of Object.entries(states)) {
    stopped = !!state.stopped;
    own.agent.running = !stopped;
    answer = { ok: true, state, age: 0 };
    const show = async (page) => { const root = el('div'); desk.mount(root, page); await null; await new Promise((r) => realTimeout(r, 0)); const k = keys(root); return [k, () => desk.unmount(), root]; };
    later = [];
    const [table, off, root] = await show('table');
    out[name] = { table };
    if (read) out[name].acts = acts(root);
    if (stopped && read) {          // … and nobody answers any more: a question fails, or never comes back. 15 seconds later that may still be a healthy server, 20 seconds later nothing that stood there counts
      answer = { ok: false };
      hang = turns++ % 2 === 1;
      const go = async (ms) => { skip += ms; const run = later; later = []; run.forEach((f) => f()); await new Promise((r) => realTimeout(r, 0)); };
      if (!hang) { await go(15500); out[name].soon = keys(root); }
      await go(hang ? 20100 : 4600);
      out[name].silent = keys(root);
      out[name].buttons = acts(root);
      hang = false;
    }
    if (stopped) await pressed(name, state.press, root, () => root);
    off();
    if (stopped) { stopped = false; own.agent.running = true; answer = { ok: false }; await show('').then((x) => x[1]()); continue; }
    const [consult, off2, ward] = await show('');
    out[name] = { reception: keys((await desk.reception()).bubble), consult: read ? { ...consult, ...keys(open('patients')) } : [...new Set([...consult, ...keys(open('patients'))])], record: keys(open('file')), table, ...(read ? { acts: [...out[name].acts, ...acts(ward), ...acts(open('patients'))] } : {}) };
    let turn = null;
    const button = (k) => { turn = null; walk(parts.find((x) => x.id === 'file').section(), (x) => { if (x.tag === 'button' && x.textContent.includes(`‹${k}›`)) turn = x; }); return turn; };
    if (button('sheet.show')) { turn.onclick(); const paper = open('file'); out[name].sheet = keys(paper); const at = el('div'); walk(paper, (x) => { if (x.className === 'hc-sheet-disk') at.append(x); }); out[name].at_disk = keys(at); button('sheet.back').onclick(); }
    await pressed(name, state.press, ward, () => open('schedule'));
    off2();
  }
  console.log(JSON.stringify(out));
})();
JS);
    exec('cd ' . escapeshellarg($tmp) . ' && ' . escapeshellarg(testsNode()) . ' page.js ' . implode(' ', array_map('escapeshellarg', [OFFICE_DIR . '/public/desks/hippocrash/desk.js', OFFICE_DIR . '/public/desks/hippocrash/lang/' . ($lang ?: 'en') . '.json', "$tmp/states.json", $lang === '' ? '0' : '1'])) . ' 2>&1', $said);
    return json_decode(implode("\n", $said), true) ?? ['it said' => [implode("\n", array_slice($said, 0, 12))]];
}

/** The two rules every page takes its advice from, each line of them by itself */
function testHippoRules(): void
{
    $way = ['the good table, the kernel has another' => ['restart', 'lag', null, true], 'nothing is wrong' => [null, 'ok', 'proof', true], 'another table to the same files' => [null, 'alike', 'mine', true], 'nobody looked' => [null, 'unseen', null, true],
        'Unraid builds it anew' => ['wait', 'gone', 'placed', true], 'another file system has its place' => ['forum', 'changed', null, true], '… and the sheet has blocks' => ['forum', 'changed', 'fs', true], 'he can help' => ['operate', 'gone', null, true],
        'not examined well enough' => ['examine', 'gone', 'examine', true], 'it moved to another place' => ['examine', 'gone', 'moved', true], 'the flash has an older record' => ['examine', 'gone', 'flash', true],
        'its self-test runs' => ['again', 'gone', 'test', true], 'somebody has it open' => ['again', 'gone', 'held_open', true], 'a kind he can\'t read' => ['sheet', 'gone', 'fs', true], '… and no sheet for it' => ['forum', 'gone', 'fs', false],
        'its mark is gone' => ['sheet', 'gone', 'bare', true], 'nothing of it is there' => ['forum', 'gone', 'proof', true], 'an old table' => ['forum', 'gone', 'long', true]];
    foreach ($way as $what => [$want, $state, $cant, $sheet]) {
        same("hippo rules: what there is to do: $what", $want, hippoWay($state, $cant, $sheet));
    }
    same('hippo rules: … nothing of it is there, but the sheet has its encryption header', 'sheet', hippoWay('gone', 'proof', true, true));

    $hope = ['its table is gone, nobody here helps' => [true, 'gone', 'forum', 'proof', null, 1], 'its file system' => [true, 'mark', 'forum', 'proof', null, 1], 'he can help' => [false, 'gone', 'operate', null, null, 1], 'the sheet can' => [false, 'gone', 'sheet', 'bare', null, 1],
        'another file system stands there: something was written' => [false, 'changed', 'forum', null, null, 1], 'it has faults: every hour counts' => [false, 'gone', 'forum', 'errors', null, 1], 'its key area is lost' => [false, 'gone', 'forum', 'proof', 'lost', 1],
        'Unraid writes to it' => [false, 'gone', 'wait', 'placed', null, 1], 'one of two: the other may have it all' => [false, 'gone', 'forum', 'proof', null, 2]];
    foreach ($hope as $what => [$want, $state, $todo, $cant, $head, $mates]) {
        same("hippo rules: may it be said that there is a chance as long as nobody writes: $what", $want, hippoHope($state, $todo, $cant, $head, $mates));
    }
    $row = fn (string $name, string $state, ?string $todo = null, array $more = []): array => $more + ['name' => $name, 'state' => $state, 'todo' => $todo, 'cant' => null, 'place' => 'pool', 'mates' => 1];
    $ok = $row('disk1', 'ok');
    $may = fn (array $rows, array $away = [], bool $looked = true, ?array $bad = null, ?string $job = null, array $places = [], string $md = 'STOPPED'): array => hippoMayStart($rows, $away, $places, $md, $looked, $bad, $job);
    $start = ['all is well' => [['do' => 'start', 'pools' => [], 'none' => []], [$ok]], 'nobody looked yet' => [['do' => 'look'], [$ok], [], false], 'an ill one is missing' => [['do' => 'missing', 'name' => 'disk9', 'else' => ['stuck']], [$ok, $row('tank', 'gone', 'operate')], [['name' => 'disk9']]],
        'broken off' => [['do' => 'look', 'name' => 'tank'], [$ok], [], true, ['name' => 'tank', 'broken' => true]], 'half written' => [['do' => 'first', 'name' => 'tank'], [$ok], [], true, ['name' => 'tank', 'broken' => false]],
        'he can help with one' => [['do' => 'first', 'name' => 'tank'], [$row('cache', 'gone', 'sheet'), $row('tank', 'gone', 'operate')]], 'the sheet can' => [['do' => 'first', 'name' => 'cache'], [$row('disk1', 'gone', 'forum', ['place' => 'data']), $row('cache', 'gone', 'sheet')]],
        'somebody has one open, so he could not look' => [['do' => 'first', 'name' => 'tank'], [$ok, $row('tank', 'unknown', null, ['cant' => 'held_zfs'])]], 'an array disk nobody can help' => [['do' => 'ask', 'name' => 'disk2'], [$row('disk2', 'gone', 'forum', ['place' => 'data'])]],
        'one laid out anew: fine if that was the user' => [['do' => 'ask', 'name' => 'disk2', 'own' => true], [$ok, $row('disk2', 'changed', 'forum', ['place' => 'data'])]],
        'one of a pool of two' => [['do' => 'ask', 'name' => 'tank'], [$row('tank', 'gone', 'forum', ['mates' => 2])]], 'a pool\'s only disk' => [['do' => 'start', 'pools' => ['tank'], 'none' => []], [$ok, $row('tank', 'gone', 'forum')]],
        'the kernel has another table' => [['do' => 'restart', 'none' => []], [$row('disk1', 'lag', 'restart')]], 'Unraid builds one anew' => [['do' => 'wanted', 'what' => ['rebuilds' => ['disk1']], 'pools' => [], 'none' => []], [$row('disk1', 'gone', 'wait', ['place' => 'data'])], [], true, null, [['name' => 'disk1', 'place' => 'data', 'how' => 'rebuilds']]],
        'one came back, and nobody looked at it' => [['do' => 'look', 'name' => 'disk2'], [$ok, $row('disk2', 'unseen', null, ['place' => 'data'])]], 'one he never examined' => [['do' => 'start', 'pools' => [], 'none' => ['disk2']], [$ok, $row('disk2', 'none', null, ['place' => 'data'])]],
        'the kernel has another table at one, and of another one he knows nothing' => [['do' => 'later', 'name' => 'disk2', 'else' => ['stuck']], [$row('disk1', 'lag', 'restart'), $row('disk2', 'unknown', null, ['place' => 'data', 'cant' => 'errors'])]],
        '… and another one he never examined' => [['do' => 'restart', 'none' => ['disk2']], [$row('disk1', 'lag', 'restart'), $row('disk2', 'none', null, ['place' => 'data'])]],
        'a good table, and the file system isn\'t there: fine if that was the user' => [['do' => 'ask', 'name' => 'disk2', 'own' => true], [$ok, $row('disk2', 'mark', 'forum', ['place' => 'data', 'cant' => 'proof'])]], '… its key area is damaged' => [['do' => 'ask', 'name' => 'disk2'], [$ok, $row('disk2', 'mark', 'forum', ['place' => 'data', 'cant' => 'keys'])]],
        'its table is gone and is said to come back by itself, but Unraid says nothing of it' => [['do' => 'ask', 'name' => 'disk1'], [$row('disk1', 'gone', 'wait', ['place' => 'data'])]],
        'nobody looked yet, and one was ill before' => [['do' => 'look', 'name' => 'disk2'], [$ok, $row('disk2', 'unseen', null, ['hurt' => true])], [], false],
        'another disk in its place, and one is missing' => [['do' => 'swapped', 'name' => 'disk2', 'else' => ['read'], 'pools' => [], 'none' => []], [$ok], [], true, null, [['name' => 'disk1', 'place' => 'data', 'how' => 'absent'], ['name' => 'disk2', 'place' => 'data', 'how' => 'swapped']]],
        'a pool\'s is missing' => [['do' => 'absent', 'name' => 'tank', 'pool' => true, 'else' => ['read'], 'pools' => [], 'none' => []], [$ok], [], true, null, [['name' => 'tank', 'place' => 'pool', 'how' => 'absent']]],
        'one of the array\'s is missing, and he couldn\'t look at another: no word of starting without it' => [['do' => 'absent', 'name' => 'disk1', 'else' => ['stuck'], 'pools' => [], 'none' => []], [$row('disk2', 'unknown', null, ['place' => 'data', 'cant' => 'errors'])], [], true, null, [['name' => 'disk1', 'place' => 'data', 'how' => 'absent', 'parity' => true]], 'DISABLE_DISK'],
        '… and that is all: parity stands in' => [['do' => 'absent', 'name' => 'disk1', 'else' => ['parity'], 'pools' => [], 'none' => []], [$ok], [], true, null, [['name' => 'disk1', 'place' => 'data', 'how' => 'absent', 'parity' => true]], 'DISABLE_DISK'],
        '… two are missing: what Unraid does then stands on its page' => [['do' => 'absent', 'name' => 'disk1', 'else' => ['read'], 'pools' => [], 'none' => []], [$ok], [], true, null, [['name' => 'disk1', 'place' => 'data', 'how' => 'absent', 'parity' => true], ['name' => 'disk3', 'place' => 'data', 'how' => 'absent', 'parity' => true]], 'DISABLE_DISK'],
        'he couldn\'t read one, and Unraid has a word for it he doesn\'t know: no restart for the other' => [['do' => 'later', 'name' => 'disk2', 'else' => ['stuck']], [$row('disk1', 'lag', 'restart'), $row('disk2', 'unknown', null, ['place' => 'data', 'cant' => 'assigned'])], [], true, null, [['name' => 'disk2', 'place' => 'data', 'how' => 'main']]], '… and another one is ill: that comes first' => [['do' => 'ask', 'name' => 'disk2'], [$row('disk2', 'gone', 'forum', ['place' => 'data'])], [], true, null, [['name' => 'tank', 'place' => 'pool', 'how' => 'absent']]],
        'one is out of service' => [['do' => 'wanted', 'what' => ['emulated' => ['disk2']], 'pools' => [], 'none' => []], [$ok, $row('disk2', 'unknown', null, ['place' => 'data', 'cant' => 'errors'])], [], true, null, [['name' => 'disk2', 'place' => 'data', 'how' => 'emulated']]],
        '… and Unraid says something else of another' => [['do' => 'main'], [$ok], [], true, null, [['name' => 'disk2', 'place' => 'data', 'how' => 'emulated'], ['name' => 'disk3', 'place' => 'data', 'how' => 'main']]]];
    foreach (['DISABLE_DISK', 'RECON_DISK', 'NEW_ARRAY', 'SWAP_DSBL', 'ERROR:TOO_MANY_MISSING_DISKS', 'STARTED', 'stopped', 'brandnew', ''] as $md) {
        $start["Unraid's own word for the array is «{$md}»"] = [['do' => 'main'], [$ok], [], true, null, [], $md];
        $start["Unraid's own word for the array is «{$md}», and one is out of service"] = [['do' => 'main'], [$ok], [], true, null, [['name' => 'disk2', 'place' => 'data', 'how' => 'emulated']], $md];
    }
    foreach ($start as $what => $x) {
        same("hippo rules: may the array be started: $what", $x[0], $may($x[1], $x[2] ?? [], $x[3] ?? true, $x[4] ?? null, null, ...array_slice($x, 5)));
        same("hippo rules: … while he works, or the array starts: $what", ['do' => 'wait'], $may($x[1], $x[2] ?? [], $x[3] ?? true, $x[4] ?? null, 'wait'));
        check("hippo rules: … his last job never said how it ended: $what", ($x[4] ?? null) !== null || $may($x[1], $x[2] ?? [], $x[3] ?? true, null, 'look') === ['do' => 'look', 'name' => '']);
    }
    require_once OFFICE_DIR . '/src/hippocrash-stopped.php';
    foreach (['nobody looked yet' => ['look', ['do' => 'look']], 'his last job never said how it ended' => ['waits', ['do' => 'look', 'name' => '']], 'this one first' => ['waits', ['do' => 'look', 'name' => 'tank']], 'Unraid reads anew what he has just written' => ['works', ['do' => 'settle']], 'he works' => ['works', ['do' => 'start'], ['do' => 'write']], 'he looks' => ['looks', ['do' => 'start'], ['do' => 'look']], 'yes' => [null, ['do' => 'start', 'pools' => [], 'none' => []]], 'yes, and one he never examined' => ['unsure', ['do' => 'start', 'pools' => [], 'none' => ['disk2']]], 'another one before the restart' => ['waits', ['do' => 'later', 'name' => 'tank']], 'one is missing' => ['unsure', ['do' => 'absent', 'name' => 'tank']], 'the array starts already' => [null, ['do' => 'wait']],
              'yes, but one pool is never to be formatted' => ['unsure', ['do' => 'start', 'pools' => ['tank']]], 'an answer nobody has thought of' => ['unsure', ['do' => 'brandnew']]] as $what => $x) {
        same("hippo rules: the notice above every page: $what", $x[0], officeHippoStoppedNotice(['begin' => $x[1], 'job' => $x[2] ?? null]));
    }
    $line = fn (array $begin): array => array_diff_key(officeHippoStoppedLine(['begin' => $begin, 'job' => null]), ['desk' => 1, 'page' => 1]);
    same('hippo rules: the notice above every page: what he says goes first; where he speaks against the start, nothing of what comes back once the array runs; nothing to say: a way there, no more',
        [['state' => 'look', 'first' => true], ['state' => 'waits', 'first' => true, 'stop' => true], ['state' => 'unsure', 'first' => true], []],
        [$line(['do' => 'look']), $line(['do' => 'first', 'name' => 'tank']), $line(['do' => 'brandnew']), $line(['do' => 'start', 'pools' => [], 'none' => []])]);
}

/** What a user does on his page and what it says then: the date in the question, an examination that is refused or lost, his picture, and where only the forum helps */
function testHippoPressed(): void
{
    if (testsNode() === '') {
        check('hippo pressed: node is missing here - skipped', true);
        return;
    }
    $boot = $GLOBALS['hippoBoot'] ?? null;
    $of = function (string $label, callable $do) use ($boot): array {
        $o = new HippoOpBench('hippo-pressed', $label);
        try {
            return $do($o);
        } finally {
            $o->close();
            $GLOBALS['hippoBoot'] = $boot;
        }
    };
    $op = fn (): array => ['v' => 1, 'time' => time(), 'stopped' => true, 'op' => hippoOpState($GLOBALS['hippoPaths'])];
    $gone = fn (HippoOpBench $o) => [$o->b->write('sdh', HIPPO_MIB, str_repeat("\0", 2 * HIPPO_MIB)), $o->accident('sdh', 'zero')];           // a pool's only disk, its file system too
    $shut = ['fsStatus' => 'Unmountable: Unsupported or no file system'];
    $fresh = $of('mbr', function (HippoOpBench $o) use ($op): array { $o->accident('sdc', 'zero'); $o->job('look'); return $op(); });
    $well = $of('mbr', function (HippoOpBench $o): array { $o->up(); return hippoAdviceRuns($o); });
    $ill = $of('gpt', function (HippoOpBench $o) use ($gone, $shut): array { $o->up(); $gone($o); $GLOBALS['hippoBoot'] = 'boot-2'; $o->ini['tank'] = $shut + $o->ini['tank']; $o->up(); $o->b->exam(); return hippoAdviceRuns($o); });
    $stuck = $of('gpt', function (HippoOpBench $o) use ($gone, $op): array { $gone($o); $o->job('look'); return $op(); });
    $steps = function (array $var, bool $second = false) use ($of): array {          // disk1 is healed, the array runs again, and it was examined: only the parity check is due; $second: another disk is ill now, and nobody examined since
        return $of('mbr', function (HippoOpBench $o) use ($var, $second): array {
            $o->accident('sdc', 'zero');
            $o->operate('disk1');
            if ($second) {
                $o->accident('sdh', 'zero');
                $GLOBALS['hippoBoot'] = 'boot-2';
                $o->ini['tank'] = ['fsStatus' => 'Unmountable: Unsupported or no file system'] + $o->ini['tank'];
            }
            $o->up();
            if (!$second) {
                $x = json_decode((string) file_get_contents(hippoOpLog()), true);
                $x['ops'][0]['at'] -= 3600;
                file_put_contents(hippoOpLog(), json_encode($x));
                $o->b->exam();
            }
            return ['press' => ['key' => 'none']] + hippoAdviceRuns($o, $var);
        });
    };
    $check = ['mdResyncPos' => '1000', 'mdResyncSize' => '9000', 'mdResync' => '9000', 'mdResyncAction' => 'check P', 'mdResyncCorr' => '1'];
    $aged = $well;
    $aged['file']['at'] = $aged['file']['last']['at'] = time() - 3 * 86400;
    $runs = array_replace_recursive($well, ['mapping' => true, 'file' => ['run' => ['n' => 0, 'of' => 2, 'name' => 'disk1']]]);
    $exam = fn (array $x): array => ['press' => $x + ['key' => 'exam.now', 'yes' => true]] + $well;
    $later = $well;
    $later['file']['at'] = $later['file']['last']['at'] = $well['file']['last']['at'] + 5;
    $states = [
        'ask' => ['press' => ['key' => 'op.go', 'answer' => ['ok' => true]]] + $fresh,
        'refused' => $exam(['answer' => ['ok' => false, 'error' => ['key' => 'not_now_parity']]]),
        'lost' => $exam(['answer' => ['ok' => true, 'state' => $runs], 'then' => $well]),
        'done' => $exam(['answer' => ['ok' => true, 'state' => $runs], 'then' => $later]),
        'ill' => ['press' => ['key' => 'none']] + $ill,
        'stuck' => $stuck,
        'aged' => ['press' => ['key' => 'none']] + $aged,
        'due' => $steps([]),
        'checks' => $steps($check),
        'only reads' => $steps(['mdResyncCorr' => '0'] + $check),
        'due, another ill' => $steps([], true),
    ];
    $tmp = hardeningTmp('hippo-pressed-page');
    @mkdir($tmp, 0700, true);
    $page = hippoAdvicePage($tmp, $states);
    exec('rm -rf ' . escapeshellarg($tmp));
    if (isset($page['it said'])) {
        same('hippo pressed: the page could be drawn', null, $page['it said'][0]);
        return;
    }
    $has = fn (?array $keys, string ...$want): array => array_map(fn (string $k): bool => in_array($k, (array) $keys, true), $want);
    same('hippo pressed: the question before he writes, for a disk examined once: only if nobody divided it anew since that day', [true, true], [is_int($fresh['op']['disks'][0]['t'] ?? null), in_array('op.ask_since', (array) $page['ask']['pressed']['ask'], true)]);
    same('hippo pressed: an examination the agent refuses: that, and why, stays on the page', [true, true], $has($page['refused']['pressed']['page'], 'exam.refused', 'errors.not_now_parity'));
    same('hippo pressed: one that leaves nothing behind: said too, and not «done»', [true, true, false], [...$has($page['lost']['pressed']['page'], 'exam.failed', 'exam.why.lost'), in_array('exam.done', $page['lost']['pressed']['toasts'], true)]);
    same('hippo pressed: one that went through: «done», and nothing of a failure', [false, false, true], [...$has($page['done']['pressed']['page'], 'exam.failed', 'exam.refused'), in_array('exam.done', $page['done']['pressed']['toasts'], true)]);
    same('hippo pressed: his picture carries the mark while a disk needs somebody, and only then', ['alarm', ''], [$page['ill']['pressed']['mood'], $page['done']['pressed']['mood']]);
    same('hippo pressed: the reception says of when «nothing stood out» is, once that is more than a day ago', [true, false], [in_array('op.none_at', $page['aged']['pressed']['facts'], true), in_array('op.none_at', $page['done']['pressed']['facts'], true)]);
    $parity = fn (string $what): array => $has($page[$what]['consult'], 'op.next.parity', 'op.next.parity_runs', 'board.main');
    same('hippo pressed: the parity check: due, with the way to it · while exactly that one runs: that · one that corrects nothing is another one', [[true, false, true], [false, true, true], [true, false, true]], [$parity('due'), $parity('checks'), $parity('only reads')]);
    same('hippo pressed: a green card, and another disk is ill now: the card steps aside', [true, false], [in_array('op.back', $page['due']['consult'], true), in_array('op.back', $page['due, another ill']['consult'], true)]);
    foreach (['ill' => ['consult', 'table'], 'stuck' => ['table']] as $what => $places) {
        foreach ($places as $at) {
            same("hippo pressed: where only the forum helps ($what, $at): the way there, what it will ask for, and what is left to hope for", [true, true, true], $has($page[$what][$at], 'board.forum', 'board.diag', 'board.hope'));
        }
    }
}

/** His picture with the Team Lead's red mark on it, packed with the desk */
function testHippoPicture(): void
{
    $of = fn (string $f): string => (string) @file_get_contents(OFFICE_WEB . "/desks/$f");
    [$a, $b] = [$of('hippocrash/avatar.svg'), $of('hippocrash/avatar-alarm.svg')];
    preg_match('/<circle cx="50" cy="50" r="12".*(?=<\/svg>)/s', $of('caretaker/avatar-todo.svg'), $m);
    $bare = fn (string $x): string => (string) preg_replace('/<title>.*?<\/title>/', '', $x);
    same('hippo picture: the same picture, with the same mark the Team Lead has', str_replace('</svg>', ($m[0] ?? '?') . '</svg>', $bare($a)), $bare($b));
}

/**
 * Two disks are ill. First the one nothing runs on any more — unless its way is to stop the array while the other one's board says to leave it running or to copy first: whoever follows the first board then loses the files of the second.
 * Whatever Unraid lists first, on the board, at the reception and in the sentence before the stop
 */
function testHippoUrgent(): void
{
    $gone = fn (string $dev) => fn (HippoOpBench $o) => $o->accident($dev, 'zero', false);
    $hole = fn (string $dev, int $at) => fn (HippoOpBench $o) => $o->b->write($dev, $at, str_repeat("\0", 2 * HIPPO_MIB));
    $mark = function (HippoOpBench $o): void { $o->b->write('sdc', 32768, "\0\0\0\0"); $o->b->marks['sdc1'] = $o->b->marks['md1p1'] = []; };
    // what happens to tank, which isn't mounted any more · to disk1, which still is: [who comes first, whose board sends to copy the other one first]
    $pairs = [
        'he can operate tank, disk1 has lost its mark' => [[$gone('sdh')], [$mark], ['disk1', 'tank'], ['tank' => ['disk1']]],
        'he can operate tank, disk1 has lost its table and he can\'t help' => [[$gone('sdh')], [$hole('sdc', 32768), $gone('sdc')], ['disk1', 'tank'], ['tank' => ['disk1']]],
        'he can operate both, and disk1 is to be copied before' => [[$gone('sdh')], [$gone('sdc')], ['disk1', 'tank'], ['tank' => ['disk1']]],
        'he can\'t help tank, so nobody is sent to stop anything for it' => [[$hole('sdh', HIPPO_MIB), $gone('sdh')], [$gone('sdc')], ['tank', 'disk1'], []],
        'tank alone' => [[$gone('sdh')], [], ['tank'], []],
    ];
    $states = $want = [];
    foreach ($pairs as $what => [$tank, $disk1, $order, $first]) {
        foreach (['disk1', 'tank'] as $top) {
            $o = new HippoOpBench('hippo-urgent', 'gpt');
            $boot = $GLOBALS['hippoBoot'] ?? null;
            try {
                $o->ini = [$top => $o->ini[$top]] + $o->ini;
                $o->up();
                array_map(fn (callable $do) => $do($o), $tank);
                $o->kernel('sdh');
                $GLOBALS['hippoBoot'] = 'boot-2';
                $o->ini['tank'] = ['fsStatus' => 'Unmountable: Unsupported or no file system'] + $o->ini['tank'];
                $o->up();
                array_map(fn (callable $do) => $do($o), $disk1);
                $o->b->exam();
                $states["$what, Unraid lists $top first"] = $s = hippoAdviceRuns($o);
                $bad = array_filter($s['patients'], fn (array $p): bool => $p['verdict'] === 'bad');
                $says = array_filter(array_map(fn (array $p): array => array_merge(...array_map(fn (array $c): array => in_array('@copy_first', array_column($c['board']['parts'] ?? [], 0), true) ? $c['p']['first'] : [], $p['cases'])), array_column($bad, null, 'name')));
                same("hippo urgent: $what, Unraid lists $top first", [$order, $first], [array_column($bad, 'name'), $says]);
                foreach ($says === [] ? [] : [$bad[array_search('tank', array_column($s['patients'], 'name'), true)]] as $p) {
                    $keys = array_column($p['cases'][0]['board']['parts'], 0);
                    check("hippo urgent: $what, Unraid lists $top first: … before the stop, not after it", array_search('@copy_first', $keys, true) < array_search('@back_op', $keys, true), implode(' ', $keys));
                }
            } finally {
                $o->close();
                $GLOBALS['hippoBoot'] = $boot;
            }
        }
    }
    // a board kept from an earlier look has the sentence of that day: it goes with its reason
    $kept = ['name' => 'tank', 'cases' => [['sit' => 'locked', 'p' => ['name' => 'tank', 'first' => ['disk1']], 'board' => ['parts' => [['diag', 's'], ['@copy_first', 's'], ['locked', 'nsn']]]]]];
    same('hippo urgent: nobody is to be copied first any more: the sentence goes', [['name' => 'tank'], ['diag', 'locked']], [($c = hippoCopyFirst($kept, [])['cases'][0])['p'], array_column($c['board']['parts'], 0)]);
    // every sentence of a board, in two languages: whoever is sent to stop the array, to restart the server or to switch it off stands in HIPPO_STOPS, whoever is to copy first in HIPPO_HOLDS — or here, and why not
    $not = ['@stay' => 'warns', '@stay_op' => 'warns', '@mark_held' => 'warns', '@why_hold' => 'warns', '@later' => 'warns', '@later_parity' => 'warns', '@lag_later' => 'warns', '@copy_first' => 'it is that warning', 'exposed' => 'warns, and copies first',
            'diag' => 'what a restart takes away', '@diag_too' => 'what a restart takes away', 'start' => 'only the setting for the start by itself'];
    $backup = ['idle', 'errors', 'checksums', '@wear', '@reads', '@later', '@selftest'];            // only without a backup, and it can be read again after a stop
    $closed = ['@why_log_copy', '@copy_first'];                                                      // it isn't mounted: a stop takes nothing from it · the sentence itself
    $report = ['diag', '@diag_too'];                                                                 // saves Unraid's diagnostics, none of his files
    $stops = $copies = [];
    foreach (['de' => ['/\b[Ss]topp|gestoppt|[Nn]eu (?:zu )?start|[Nn]eustart|[Aa]usschalt|[Aa]us(?:ge|zu)schalt/', '/kopieren|sichern/'], 'en' => ['/\bstop|\brestart|\breboot|\bswitch\w* .{0,25}\boff\b|\bshut\w* down|\bpower\w* off/i', '/\bcopy (?!of)|\bback up\b/i']] as $lang => [$stop, $copy]) {
        $office = json_decode((string) file_get_contents(OFFICE_WEB . "/lang/$lang.json"), true);
        $his = json_decode((string) file_get_contents(OFFICE_WEB . "/desks/hippocrash/lang/$lang.json"), true);
        foreach ([...array_map('strval', array_keys(DISKSTATE_PARTS)), ...array_map(fn (string $k): string => "@$k", array_keys(HIPPO_PARTS))] as $k) {
            $text = (string) json_encode($k[0] === '@' ? $his['board.' . substr($k, 1)] ?? '' : $office["disk.stop.$k"] ?? '', JSON_UNESCAPED_UNICODE);
            preg_match($stop, $text) === 1 && $stops[$k] = true;
            preg_match($copy, $text) === 1 && $copies[$k] = true;
        }
    }
    same('hippo urgent: a sentence that stops the array, restarts the server or switches it off, and isn\'t in HIPPO_STOPS', [], array_values(array_diff(array_keys($stops), HIPPO_STOPS, array_keys($not))));
    same('hippo urgent: … that copies first, and isn\'t in HIPPO_HOLDS', [], array_values(array_diff(array_keys($copies), HIPPO_HOLDS, $backup, $closed, $report)));
    same('hippo urgent: … and no list holds one that says nothing of the kind', [[], []], [array_values(array_diff([...HIPPO_STOPS, ...array_keys($not)], array_keys($stops))), array_values(array_diff([...$backup, ...$closed, ...$report], array_keys($copies)))]);

    // «Investigate» found why tank can't be mounted, and its way is a restart, or the server switched off
    foreach (['@why_free' => ['kind' => 'imported', 'other' => 'tank9'], '@why_direct' => ['kind' => 'unknown', 'code' => 'adapter'], '@why_cables' => ['kind' => 'reads']] as $key => $why) {
        foreach (['disk1', 'tank'] as $top) {
            $o = new HippoOpBench('hippo-urgent', 'gpt');
            try {
                $o->ini['tank'] = ['fsStatus' => 'Unmountable: Unsupported or no file system'] + $o->ini['tank'];
                $o->ini = [$top => $o->ini[$top]] + $o->ini;
                $o->up();
                $mark($o);
                $o->b->exam();
                hippoAdviceRuns($o);
                $f = $o->b->lab->facts;
                $f['why']['tank'] = $why + ['id' => hippoWhyIds('tank', $f['disks'], $f['why_start']), 'fs' => 'zfs', 'disks' => ['tank']];
                $f['look']['unmount'] += $key === '@why_cables' ? ['disk:disk7' => ['n' => 'disk7']] : [];
                $bad = array_column(array_filter(hippoPatients($f), fn (array $p): bool => $p['verdict'] === 'bad'), null, 'name');
                $keys = array_column($bad['tank']['cases'][0]['board']['parts'] ?? [], 0);
                same("hippo urgent: tank's way is $key, disk1 has lost its mark, Unraid lists $top first", [['disk1', 'tank'], ['@copy_first', $key], ['disk1']],
                    [array_keys($bad), array_values(array_intersect($keys, ['@copy_first', $key])), $bad['tank']['cases'][0]['p']['first'] ?? null], implode(' ', $keys));
            } finally {
                $o->close();
            }
        }
    }
    // a Btrfs pool lost a disk and still runs: what matters there is backed up before anyone stops the array for disk1
    foreach (['disk1', 'tank'] as $top) {
        $o = new HippoOpBench('hippo-urgent', 'gpt');
        $boot = $GLOBALS['hippoBoot'] ?? null;
        try {
            $o->ini = [$top => $o->ini[$top]] + $o->ini;
            $o->up();
            $gone('sdc')($o);
            $o->kernel('sdc');
            $GLOBALS['hippoBoot'] = 'boot-2';
            $o->ini['disk1'] = ['fsStatus' => 'Unmountable: Unsupported or no file system'] + $o->ini['disk1'];
            $o->up();
            $o->b->exam();
            hippoAdviceRuns($o);
            $f = $o->b->lab->facts;
            $f['look']['members']['btrfs:u:2'] = ['n' => 'tank2', 'id' => 'SAMPLE_TANK2', 'pool' => 'tank', 'fs' => 'btrfs', 'sit' => 'btrfs', 'busy' => false, 'filling' => false, 'off' => false, 'array' => false, 'state' => 'MISSING'];
            $bad = array_column(array_filter(hippoPatients($f), fn (array $p): bool => $p['verdict'] === 'bad'), null, 'name');
            $keys = array_column($bad['disk1']['cases'][0]['board']['parts'] ?? [], 0);
            same("hippo urgent: a disk of the Btrfs pool tank is missing, he can operate disk1, Unraid lists $top first", [['tank', 'disk1'], ['@copy_first', '@back_op'], ['tank']],
                [array_keys($bad), array_values(array_intersect($keys, ['@copy_first', '@back_op'])), $bad['disk1']['cases'][0]['p']['first'] ?? null], implode(' ', $keys));
        } finally {
            $o->close();
            $GLOBALS['hippoBoot'] = $boot;
        }
    }
    // no files lie on a parity disk: nobody is sent to copy them
    $o = new HippoOpBench('hippo-urgent', 'gpt');
    try {
        $o->up();
        $gone('sdh')($o);
        $o->b->exam();
        hippoAdviceRuns($o);
        $f = $o->b->lab->facts;
        $less = function (string $name) use ($f): array {
            $f['file'][$name] = ['state' => 'alike', 'todo' => null] + $f['file'][$name];
            $f['file'][$name]['e']['new'] = ['t' => time(), 'leads' => 'same', 'lost' => [2]] + ($f['file'][$name]['e']['table'] ?? []);
            $p = array_column(hippoPatients($f), null, 'name');
            return [in_array('table_less', array_column($p[$name]['cases'], 'sit'), true), $p['tank']['cases'][0]['p']['first'] ?? null];
        };
        same('hippo urgent: another table that lost a partition, on disk1: its files first; on the parity disk: nothing to copy there', [[true, ['disk1']], [true, null]], [$less('disk1'), $less('parity')]);
    } finally {
        $o->close();
    }

    if (testsNode() === '') {
        check('hippo urgent: node is missing here - skipped', true);
        return;
    }
    $tmp = hardeningTmp('hippo-urgent-page');
    @mkdir($tmp, 0700, true);
    $page = hippoAdvicePage($tmp, $states, 'de');
    exec('rm -rf ' . escapeshellarg($tmp));
    foreach (array_slice(array_keys($states), 0, 4) as $what) {
        same("hippo urgent: $what: the reception names disk1, and tank's board says what to copy first", [true, true], [str_contains(implode(' ', $page[$what]['reception'] ?? []), 'disk1'), str_contains($page[$what]['consult']['board.copy_first'] ?? '', 'von disk1 kopieren')]);
    }
}

/** Right after he has written, Unraid still says of the disk what was true before: for that long it is «one moment», and then the truth again */
function testHippoOpSettles(): void
{
    $o = new HippoOpBench('hippo-settles');
    try {
        $o->accident('sdc', 'foreign');
        $o->operate('disk1');
        $o->ini['disk1']['status'] = 'DISK_WRONG';
        $o->again();
        $do = fn (): string => hippoOpState($GLOBALS['hippoPaths'])['begin']['do'];
        unset($GLOBALS['hippoOpSettle']);
        $at = $do();
        $old = fn (int $s) => hippoOpNote(['at' => time() - $s - 5, 'end' => time() - $s] + hippoOps()[0]);
        $old(31);
        $then = $do();
        $old(3);
        $o->ini['disk1']['status'] = 'DISK_OK';
        $o->again();
        same('hippo settles: no yes and no alarm while Unraid reads the disk anew; half a minute later its own page has to say it; and as soon as it has read it, the array may start', ['settle', 'main', 'start'], [$at, $then, $do()]);
    } finally {
        $o->close();
    }
}

/** The words a function can answer with, out of its own text: a new one is found here, and has to be answered for below */
function hippoWordsOf(string $function): array
{
    $f = new ReflectionFunction($function);
    $text = preg_replace('~^\s*(?:/?\*|//).*$~m', '', implode('', array_slice((array) file((string) $f->getFileName()), $f->getStartLine() - 1, $f->getEndLine() - $f->getStartLine() + 1)));
    preg_match_all("/(?:=>|\?|:|return)\s*'([a-z_]+)'(?!\s*=>)/", (string) $text, $m);
    $words = array_values(array_unique($m[1]));
    sort($words);
    return $words;
}

/** «You can start the array» is never what is left over: every state there is and every reason why he couldn't look has its own answer, for a disk of the array, a pool's only one and one of several */
function testHippoMayStart(): void
{
    // state, with nothing said against it => [a disk of the array, a pool's only one, one of several]
    $states = ['ok' => ['start', 'start', 'start'], 'alike' => ['start', 'start', 'start'], 'lag' => ['restart', 'restart', 'restart'], 'unseen' => ['look', 'look', 'look'], 'none' => ['start+none', 'start', 'start+none'],
        'gone' => ['ask', 'start+pools', 'ask'], 'changed' => ['ask', 'start+pools', 'ask'], 'unknown' => ['unsure', 'start+pools', 'unsure'], 'mark' => ['ask', 'start+pools', 'ask']];
    $of = function (string $state, ?string $cant, ?string $todo = null, array $places = []): array {
        return array_map(function (array $at) use ($state, $cant, $todo, $places): string {
            $b = hippoMayStart([['name' => 'disk1', 'state' => 'ok', 'todo' => null, 'cant' => null, 'place' => 'data', 'mates' => 1], ['name' => 'X', 'state' => $state, 'todo' => $todo, 'cant' => $cant] + $at], [], array_map(fn (string $how): array => ['name' => 'X', 'place' => $at['place'], 'how' => $how], $places), 'STOPPED', true);
            return $b['do'] . (($b['pools'] ?? []) === ['X'] ? '+pools' : '') . (($b['none'] ?? []) === ['X'] ? '+none' : '');
        }, [['place' => 'data', 'mates' => 1], ['place' => 'pool', 'mates' => 1], ['place' => 'pool', 'mates' => 2]]);
    };
    $are = [...hippoWordsOf('hippoOpStands'), 'mark'];                  // (hippoOpState(): the table is good, and something else is missing)
    sort($are);
    $known = array_keys($states);
    sort($known);
    same('hippo may start: every state a look can end in is answered for here', $known, $are);
    foreach ($states as $state => $want) {
        same("hippo may start: $state", $want, $of($state, null, in_array($state, ['gone', 'changed', 'mark'], true) ? 'forum' : null));
    }
    same('hippo may start: a state nobody has thought of is no yes', ['unsure', 'unsure', 'unsure'], $of('brandnew', null));

    // … and every reason: of a disk he couldn't look at «start» is said in one case alone
    $own = ['new' => ['new', 'new', 'new']];
    $reasons = array_values(array_unique([...hippoWordsOf('hippoOpCant'), ...hippoWordsOf('hippoProofNo'), ...hippoWordsOf('hippoOpNo'), 'held_mount', 'held_open', 'held_zfs', 'held_btrfs', 'held_swap', 'held_over', 'held_loop', 'held_target', 'test', 'mute', 'unread', 'failed']));
    check('hippo may start: the reasons were found', count(array_intersect($reasons, ['assigned', 'new', 'placed', 'errors', 'moved', 'unsure', 'torn', 'other'])) >= 7, implode(' ', $reasons));
    foreach ($reasons as $cant) {
        same("hippo may start: he couldn't look at it: $cant", $own[$cant] ?? (str_starts_with($cant, 'held') ? ['first', 'first', 'first'] : ['unsure', 'start+pools', 'unsure']), $of('unknown', $cant));
    }
    $texts = (array) json_decode((string) file_get_contents(OFFICE_DIR . '/public/desks/hippocrash/lang/en.json'), true);
    same('hippo may start: … and every one of them is a sentence on the page', [], array_values(array_filter($reasons, fn (string $r): bool => !isset($texts['op.no.' . (str_starts_with($r, 'held_') ? 'held' : $r)]))));
    same('hippo may start: … and so is every answer', [], array_values(array_filter(['look', 'missing', 'first', 'new', 'ask', 'restart', 'unsure', 'start', 'pools', 'start_none', 'absent', 'swapped', 'swapped_pool', 'later', 'wanted', 'empties', 'emulated', 'rebuilds', 'main', 'unknown'], fn (string $r): bool => !isset($texts["op.next.$r"]))));
    // what nobody has thought of is no yes: «start» stands once in the code, behind the whole list, and what is left over is «unknown»
    $body = preg_match('/^function hippoMayStart\(.*?^}/ms', (string) file_get_contents(OFFICE_DIR . '/agent/desks/hippocrash-stand.php'), $m) ? $m[0] : '';
    same('hippo may start: the yes is proven, never left over', [1, 1, 1, 1], [substr_count($body, "'start'"), substr_count($body, "\$all(\$proven) => ['do' => 'start']"), substr_count($body, "default => ['do' => 'unknown'],"), substr_count($body, 'default =>')]);
    $hows = hippoWordsOf('hippoOpPlaces');
    same('hippo may start: every word Unraid may have for a place is answered for here', ['absent', 'empties', 'emulated', 'main', 'rebuilds', 'swapped'], array_values(array_diff($hows, ['parity', 'data', 'pool'])));
    foreach (['absent' => 'absent', 'emulated' => 'wanted', 'empties' => 'wanted', 'main' => 'main', 'rebuilds' => 'wanted', 'swapped' => 'swapped', 'brandnew' => 'main'] as $how => $want) {
        foreach (['ok' => null, 'none' => 'none', 'unknown' => 'placed'] as $state => $cant) {
            same("hippo may start: Unraid changes something at a place, so it is never a plain yes: $how, $state", [$want, $state === 'unknown' && in_array($how, ['absent', 'swapped'], true) ? "$want+pools" : $want, $want], $of($state, $cant, null, [$how]));
        }
    }
    same('hippo may start: ill, and Unraid would empty it: that is said first', ['new', 'new', 'new'], $of('gone', 'new', 'forum'));
}

/** The bench's server as it stands, running: what his page gets from the agent */
function hippoAdviceRuns(HippoOpBench $o, array $var = []): array
{
    $o->b->lab->look($o->ini, time(), watchDisksPool('ok'), $var);
    hippoFlashIll($o->b->lab->facts['disks'], [], $o->b->lab->facts['file']);
    $state = json_decode((string) json_encode(hippoState($o->b->lab->facts, [], [])), true);
    return json_decode((string) json_encode(['looking' => false, 'mapping' => false, 'trouble' => null] + hippoPageNow($state) + $state), true);
}

function testHippoAdvice(): void
{
    if (testsNode() === '') {
        check('hippo advice: node is missing here - skipped', true);
        return;
    }
    $other = function (HippoOpBench $o, string $dev): void {          // laid out anew by the user, with another file system in it
        $size = (int) filesize($o->b->at[$dev][0]);
        $o->accident($dev, 'foreign');
        $o->b->write($dev, HIPPO_MIB + 1080, "\x53\xef");
        $o->b->write($dev, HIPPO_MIB + 1128, str_repeat("\x11", 16));
        unset($size);
    };
    $mine = function (HippoOpBench $o, string $dev): void {           // another table that leads to the same files: only its signature is another one
        $o->b->write($dev, 440, 'mine');
    };
    $bare = fn (HippoOpBench $o, string $dev) => $o->b->write($dev, 32768, "\0\0\0\0");
    $hole = fn (HippoOpBench $o, string $dev) => $o->b->write($dev, 32768, str_repeat("\0", 2 * HIPPO_MIB));
    $exam = function (HippoOpBench $o) use (&$ago): void { $o->up(); $o->b->exam(); $ago(); };
    $shut = ['fsStatus' => 'Unmountable: Unsupported or no file system'];
    $away = function (HippoOpBench $o): void { $o->ini['disk1'] = ['id' => '', 'device' => '', 'status' => 'DISK_NP'] + $o->ini['disk1']; $o->again(); };
    $back = function (HippoOpBench $o): void {                         // the good table written back by another program, and the kernel not told
        [$f] = $o->b->at['sdc'];
        $tail = (int) filesize($f) - 33 * 512;
        [$a, $z] = [(string) file_get_contents($f, false, null, 0, 32768), (string) file_get_contents($f, false, null, $tail)];
        $o->accident('sdc', 'foreign');
        $o->b->write('sdc', 0, $a);
        $o->b->write('sdc', $tail, $z);
    };
    $undo = fn (HippoOpBench $o) => $o->job('undo', hippoOps()[0]['op']);
    $later = function (): void {                                       // a second between the way back and his own look after it; the whole look was a while ago
        hippoOpNote(['since' => hippoOps()[0]['since'] - 1] + hippoOps()[0]);
        hippoOpKeep('look', ['at' => hippoOpKept('look')['at'] - 60] + hippoOpKept('look'));
    };
    // state: [which table the disks have, what happens, what the page is to advise — running: everywhere the same, unless a place has its own line]
    $gone = ['consult' => 'no-restart operate', 'record' => 'operate', 'table' => 'can-help no-restart operate', 'sheet' => 'operate'];
    $well = ['consult' => 'nobody', 'table' => 'nobody none-needed'];
    $runs = [
        'nothing happened' => ['mbr', fn ($o) => $exam($o), $well],
        'its table is gone' => ['mbr', function ($o) use ($exam) { $o->accident('sdc', 'zero', false); $exam($o); }, $gone],
        'its table is gone, a GPT' => ['gpt', function ($o) use ($exam) { $o->accident('sdc', 'zero'); $exam($o); }, $gone],
        'a foreign table, and the server knows it' => ['mbr', function ($o) use ($exam) { $o->accident('sdc', 'foreign'); $exam($o); }, $gone],
        'a foreign table, and the server still works with the old one' => ['mbr', function ($o) use ($exam) { $o->accident('sdc', 'foreign', false); $exam($o); }, $gone],
        'a pool\'s disk, a foreign table' => ['gpt', function ($o) use ($exam) { $o->accident('sdh', 'foreign'); $exam($o); }, $gone],
        'a pool\'s disk, its table gone, started since' => ['gpt', function ($o) use ($exam, $shut) { $o->accident('sdh', 'zero'); $GLOBALS['hippoBoot'] = 'boot-2'; $o->ini['tank'] = $shut + $o->ini['tank']; $o->up(); }, ['consult' => 'operate', 'record' => 'operate', 'table' => 'can-help operate', 'sheet' => 'operate']],
        'another table that leads to the same files' => ['mbr', function ($o) use ($exam, $mine) { $mine($o, 'sdc'); $exam($o); }, $well],
        'laid out anew, with another file system in it' => ['mbr', function ($o) use ($exam, $other) { $other($o, 'sdc'); $exam($o); }, ['consult' => 'that-was-me', 'record' => 'that-was-me', 'table' => 'cannot-help that-was-me']],
        'the good table is there, the server works with another' => ['mbr', function ($o) use ($exam, $back) { $back($o); $exam($o); }, ['consult' => 'restart', 'table' => 'cannot-help restart']],
        'its table is gone and its mark: only the sheet' => ['mbr', function ($o) use ($exam, $bare) { $bare($o, 'sdc'); $o->accident('sdc', 'zero', false); $exam($o); }, ['consult' => 'no-restart sheet', 'record' => 'sheet', 'table' => 'cannot-help no-restart sheet']],
        'its table is gone and its file system: nobody here' => ['mbr', function ($o) use ($exam, $hole) { $hole($o, 'sdc'); $o->accident('sdc', 'zero', false); $exam($o); }, ['consult' => 'forum no-restart', 'record' => 'forum', 'table' => 'cannot-help forum no-restart', 'sheet' => 'forum']],
        'operated, and it is back' => ['mbr', function ($o) use ($exam) { $o->accident('sdc', 'zero'); $exam($o); $o->stop(); $o->operate('disk1'); $o->up(); }, ['consult' => 'examine open-files parity', 'table' => 'examine none-needed open-files parity']],
        'operated, and examined since' => ['gpt', function ($o) use ($exam) { $o->accident('sdh', 'zero'); $exam($o); $o->stop(); $o->operate('tank'); $x = json_decode((string) file_get_contents(hippoOpLog()), true); $x['ops'][0]['at'] -= 3600; file_put_contents(hippoOpLog(), json_encode($x)); $exam($o); }, $well],
        'operated, the server needs a start, and only the array got one' => ['mbr', function ($o) use ($exam) { $o->accident('sdc', 'foreign'); $exam($o); $o->stop(); $o->told = 1; $o->operate('disk1'); $o->up(); }, ['consult' => 'parity restart', 'table' => 'none-needed parity restart']],
        'taken back' => ['mbr', function ($o) use ($exam, $undo) { $o->accident('sdc', 'zero'); $exam($o); $o->stop(); $o->operate('disk1'); $undo($o); $o->up(); }, $gone],
        'broken off before anything was written' => ['mbr', function ($o) use ($exam) {
            $o->accident('sdc', 'zero'); $exam($o); $o->stop(); $o->before['write'] = function ($o): void { $o->before = []; throw new RuntimeException('killed'); }; $o->operate('disk1'); $o->up();
        }, ['consult' => 'examine-first no-restart', 'record' => 'examine-first', 'table' => 'examine-first no-restart']],
        'only a GPT\'s second copy is missing' => ['gpt', function ($o) use ($exam) { $o->accident('sdc', 'end'); $exam($o); }, $well],
        'the server works with another table at one disk, and at a second one it is gone' => ['gpt', function ($o) use ($exam, $back) { $back($o); $o->accident('sdh', 'foreign'); $exam($o); }, $gone],
        'he looked with the array stopped and can\'t help, and the array was started' => ['gpt', function ($o) use ($exam, $shut) { $exam($o); $o->b->write('sdh', HIPPO_MIB, str_repeat("\0", 2 * HIPPO_MIB)); $o->accident('sdh', 'zero'); $o->stop(); $o->job('look'); $o->kernel('sdh'); $o->ini['tank'] = $shut + $o->ini['tank']; $o->up(); }, ['consult' => 'examine forum', 'record' => 'forum', 'table' => 'cannot-help examine forum', 'sheet' => 'forum']],
        'operated and examined since, parity is still due, and another disk is ill now' => ['gpt', function ($o) use ($exam) { $o->accident('sdc', 'zero'); $exam($o); $o->stop(); $o->operate('disk1'); $x = json_decode((string) file_get_contents(hippoOpLog()), true); $x['ops'][0]['at'] -= 3600; file_put_contents(hippoOpLog(), json_encode($x)); $o->accident('sdh', 'zero'); $exam($o); }, ['consult' => 'operate', 'record' => 'operate', 'table' => 'can-help operate', 'sheet' => 'operate']],
        'operated, and it can\'t be mounted' => ['gpt', function ($o) use ($exam, $shut) { $o->accident('sdc', 'zero'); $exam($o); $o->stop(); $o->operate('disk1'); $GLOBALS['hippoBoot'] = 'boot-2'; $o->ini['disk1'] = $shut + $o->ini['disk1']; $o->up(); }, ['consult' => 'examine', 'table' => 'examine none-needed']],
        'Unraid builds it anew' => ['mbr', function ($o) use ($exam) { $o->accident('sdc', 'zero'); $exam($o); $o->ini['disk1']['status'] = 'DISK_INVALID'; $o->up(); }, ['record' => 'wait', 'table' => 'nobody none-needed']],
        'the way back broken off, and the array was started' => ['mbr', function ($o) use ($exam, $undo) {
            $o->accident('sdc', 'zero'); $exam($o); $o->stop(); $o->operate('disk1'); $o->before['undo'] = function ($o): void { $o->before = []; throw new RuntimeException('killed'); }; $undo($o); $o->up();
        }, ['consult' => 'examine-first no-restart', 'record' => 'examine-first', 'table' => 'examine-first no-restart']],
        'its table is gone, and it has read errors' => ['mbr', function ($o) use ($exam) { $o->ini['disk1']['numErrors'] = '3'; $o->accident('sdc', 'zero'); $exam($o); }, ['consult' => 'examine forum no-restart', 'record' => 'forum', 'table' => 'cannot-help examine forum no-restart', 'sheet' => 'forum']],
    ];
    $stops = [
        'nobody looked yet' => ['mbr', fn ($o) => null, 'look | nobody-looked'],
        'nothing happened' => ['mbr', fn ($o) => $o->job('look'), 'nobody none-needed start'],
        'its table is gone' => ['mbr', function ($o) { $o->accident('sdc', 'zero'); $o->job('look'); }, 'can-help operate this-first | not-yet'],
        'a foreign table on a pool\'s disk' => ['gpt', function ($o) { $o->accident('sdh', 'foreign'); $o->job('look'); }, 'can-help operate this-first | not-yet'],
        'another table that leads to the same files' => ['mbr', function ($o) use ($mine) { $mine($o, 'sdc'); $o->job('look'); }, 'nobody none-needed start'],
        'laid out anew, with another file system in it' => ['mbr', function ($o) use ($other) { $other($o, 'sdc'); $o->job('look'); }, 'cannot-help forum forum-unless-mine that-was-me | not-yet'],
        'the good table is there, the server works with another' => ['mbr', function ($o) use ($back) { $back($o); $o->job('look'); }, 'cannot-help none-needed restart | restart'],
        'its table is gone and its mark: only the sheet' => ['mbr', function ($o) use ($bare) { $bare($o, 'sdc'); $o->accident('sdc', 'zero'); $o->job('look'); }, 'cannot-help sheet this-first | not-yet'],
        'a disk that was ill is back at its place, and nobody looked yet' => ['mbr', function ($o) use ($exam, $away) { $o->accident('sdc', 'zero'); $exam($o); hippoAdviceRuns($o); $o->stop(); $was = $o->ini['disk1']; $away($o); $o->job('look'); $o->ini['disk1'] = $was; $o->again(); }, 'look | not-yet'],
        'its table went with the array stopped, he saw it, and its place is empty now' => ['mbr', function ($o) use ($away) { $o->accident('sdc', 'zero'); $o->job('look'); $away($o); $o->job('look'); }, 'cannot-help forum-when-stuck no-start | not-yet'],
        'read errors' => ['mbr', function ($o) { $o->ini['disk1']['numErrors'] = '3'; $o->again(); $o->accident('sdc', 'zero'); $o->job('look'); }, 'cannot-help you-decide | read-first'],
        'two disks change places' => ['mbr', function ($o) { $f = json_decode((string) file_get_contents(hippoFlashFile()), true); $f['disks']['MODEL_SERIAL-disk1']['name'] = 'disk7'; file_put_contents(hippoFlashFile(), json_encode($f)); $o->accident('sdc', 'zero'); $o->job('look'); }, 'cannot-help you-decide | read-first'],
        'Unraid takes it for a new one, and parity works' => ['mbr', function ($o) { $o->ini['disk1']['status'] = 'DISK_NEW'; $o->again(); $o->accident('sdc', 'zero'); $o->job('look'); }, 'cannot-help forum | not-yet'],
        'a disk he never examined' => ['mbr', function ($o) { $f = json_decode((string) file_get_contents(hippoFlashFile()), true); unset($f['disks']['MODEL_SERIAL-disk1']); file_put_contents(hippoFlashFile(), json_encode($f)); $o->job('look'); }, 'nobody start-with-care | read-first'],
        'an array\'s disk, its file system gone too' => ['mbr', function ($o) use ($hole) { $hole($o, 'sdc'); $o->accident('sdc', 'zero'); $o->job('look'); }, 'cannot-help forum | not-yet'],
        'a pool\'s disk, its file system gone too' => ['gpt', function ($o) { $o->b->write('sdh', HIPPO_MIB, str_repeat("\0", 2 * HIPPO_MIB)); $o->accident('sdh', 'zero'); $o->job('look'); }, 'cannot-help forum start-but-never-format | read-first'],
        'operated, and it is back' => ['mbr', function ($o) { $o->accident('sdc', 'zero'); $o->operate('disk1'); }, 'none-needed parity start'],
        'operated, and another disk is still ill' => ['gpt', function ($o) { $o->accident('sdc', 'zero'); $o->accident('sdh', 'zero'); $o->operate('disk1'); $o->job('look'); }, 'operate this-first | not-yet'],
        'operated, the array ran since, and another disk is ill now' => ['gpt', function ($o) { $o->accident('sdh', 'zero'); $o->operate('tank'); $o->var['sbEvents'] = '54'; $o->again(); $o->accident('sdc', 'zero'); $o->job('look'); }, 'can-help operate this-first | not-yet'],
        'operated, the array ran since, parity is still due, and another disk is ill now' => ['gpt', function ($o) { $o->accident('sdc', 'zero'); $o->operate('disk1'); $o->var['sbEvents'] = '54'; $o->again(); $o->accident('sdh', 'zero'); $o->job('look'); }, 'can-help operate this-first | not-yet'],
        'operated, the array ran since, parity is still due, and a pool is beyond his help now' => ['gpt', function ($o) { $o->accident('sdc', 'zero'); $o->operate('disk1'); $o->var['sbEvents'] = '54'; $o->again(); $o->b->write('sdh', HIPPO_MIB, str_repeat("\0", 2 * HIPPO_MIB)); $o->accident('sdh', 'zero'); $o->job('look'); }, 'cannot-help forum start-but-never-format | read-first'],
        'operated, and the server needs a start' => ['mbr', function ($o) { $o->accident('sdc', 'foreign'); $o->told = 1; $o->operate('disk1'); }, 'none-needed parity restart | restart'],
        'broken off before anything was written' => ['mbr', function ($o) { $o->accident('sdc', 'zero'); $o->before['write'] = function ($o): void { $o->before = []; throw new RuntimeException('killed'); }; $o->operate('disk1'); }, 'look look-again operate | not-yet'],
        'half written' => ['gpt', function ($o) { $o->accident('sdh', 'zero'); $o->instead['write'] = ['dd if=$GOOD-end of=$DISK', 'false if=$GOOD-end of=$DISK']; $o->operate('tank'); }, 'again-or-undo can-help operate this-first | not-yet'],
        'half written, looked at since, and only a second copy is missing' => ['gpt', function ($o) { $o->accident('sdh', 'zero'); $o->instead['write'] = ['dd if=$GOOD-end of=$DISK', 'false if=$GOOD-end of=$DISK']; $o->operate('tank'); $x = json_decode((string) file_get_contents(hippoOpLog()), true); $x['ops'][0]['at'] -= 60; file_put_contents(hippoOpLog(), json_encode($x)); $o->job('look'); }, 'can-help no-hurry none-needed operate start'],
        'the way back broken off' => ['mbr', function ($o) use ($undo) { $o->accident('sdc', 'zero'); $o->operate('disk1'); $o->before['undo'] = function ($o): void { $o->before = []; throw new RuntimeException('killed'); }; $undo($o); }, 'look look-again | not-yet'],
        'taken back' => ['mbr', function ($o) use ($undo) { $o->accident('sdc', 'zero'); $o->operate('disk1'); $undo($o); }, 'can-help operate this-first | not-yet'],
        'only a GPT\'s second copy is missing' => ['gpt', function ($o) { $o->accident('sdc', 'end'); $o->job('look'); }, 'can-help no-hurry none-needed operate start'],
        'its table was gone, and now he can\'t look at it' => ['mbr', function ($o) use ($exam) { $o->accident('sdc', 'zero'); $exam($o); hippoAdviceRuns($o); $o->stop(); $o->b->say['sdc']['start'] = [1, '']; $o->job('look'); }, 'cannot-help this-first | not-yet'],
        'an ill disk is unplugged' => ['mbr', function ($o) use ($exam) { $o->accident('sdc', 'zero'); $exam($o); hippoAdviceRuns($o); $o->stop(); $o->ini['disk1'] = ['id' => '', 'device' => '', 'status' => 'DISK_NP'] + $o->ini['disk1']; $o->again(); $o->job('look'); }, 'cannot-help forum-when-stuck no-start | not-yet'],
        'an array\'s disk was well, and now he can\'t look at it' => ['mbr', function ($o) { $o->accident('sdc', 'zero'); $o->b->say['sdc']['start'] = [1, '']; $o->job('look'); }, 'cannot-help you-decide | read-first'],
        'a pool\'s only disk was well, and now he can\'t look at it' => ['mbr', function ($o) { $o->accident('sdh', 'zero'); $o->b->say['sdh']['start'] = [1, '']; $o->job('look'); }, 'cannot-help start-but-never-format | read-first'],
        'the way back broken off, and the look after it came a second later' => ['mbr', function ($o) use ($undo, $later) {
            $o->accident('sdc', 'zero'); $o->operate('disk1'); $o->before['undo'] = function ($o): void { $o->before = []; throw new RuntimeException('killed'); }; $undo($o);
            $later();
        }, 'look look-again | not-yet'],
        'the way back broken off, and the last whole look was before it' => ['mbr', function ($o) use ($undo) {
            $o->accident('sdc', 'zero'); $o->operate('disk1'); $o->job('look'); hippoOpNote(['at' => hippoOps()[0]['at'] - 60] + hippoOps()[0]); $o->before['undo'] = function ($o): void { $o->before = []; throw new RuntimeException('killed'); }; $undo($o);
        }, 'look look-again | not-yet'],
        'the way back broken off, and the user has looked since' => ['mbr', function ($o) use ($undo, $later) {
            $o->accident('sdc', 'zero'); $o->operate('disk1'); $o->before['undo'] = function ($o): void { $o->before = []; throw new RuntimeException('killed'); }; $undo($o);
            $later(); $o->job('look');
        }, 'none-needed parity start'],
        'he takes it back right now' => ['mbr', function ($o) { $o->accident('sdc', 'zero'); $o->operate('disk1'); hippoOpKeep('step', ['do' => 'undo', 'step' => 'write', 'name' => 'disk1', 'at' => time()]); }, 'no-start | no-start'],
        'he writes right now' => ['mbr', function ($o) { $o->accident('sdc', 'zero'); $o->job('look'); hippoOpKeep('step', ['do' => 'write', 'step' => 'write', 'name' => 'disk1', 'at' => time()]); }, 'no-start operate | no-start'],
        'he looks right now, and all was well' => ['mbr', function ($o) { $o->job('look'); hippoOpKeep('step', ['do' => 'look', 'step' => 'look', 'name' => 'disk1', 'at' => time()]); }, 'no-start | '],
        'his job was ended and never said how' => ['mbr', function ($o) { $o->job('look'); hippoOpKeep('step', ['do' => 'look', 'step' => 'look', 'name' => 'disk1', 'at' => time() - 60]); }, 'look | not-yet'],
        'the array starts, and all was well' => ['mbr', function ($o) { $o->job('look'); $o->var['fsState'] = 'Starting'; $o->again(); }, ''],
        'the array has been starting for long' => ['mbr', function ($o) { $o->job('look'); $o->var['fsState'] = 'Starting'; $o->again(); hippoOpKeep('moves', ['word' => 'Starting', 'at' => time() - 400]); }, 'diagnostics-then-restart | '],
        'the array has been starting for long, an operation was broken off' => ['mbr', function ($o) {
            $o->accident('sdc', 'zero'); $o->before['write'] = function ($o): void { $o->before = []; throw new RuntimeException('killed'); }; $o->operate('disk1');
            $o->var['fsState'] = 'Starting'; $o->again(); hippoOpKeep('moves', ['word' => 'Starting', 'at' => time() - 400]);
        }, 'look-again | not-yet'],
    ];
    $states = $want = [];
    $boot = $GLOBALS['hippoBoot'] ?? null;
    $ago = fn () => hippoFileChange(function (array $f): array {          // the examination was a while ago
        array_walk_recursive($f['disks'], function (&$x, string|int $k): void { $x = in_array($k, ['t', 'seen', 'last'], true) && is_int($x) ? $x - 600 : $x; });
        $f['at'] = ($f['at'] ?? time()) - 600;            // … and so was its own beginning and end: what it found was found in it
        $f['last']['at'] = ($f['last']['at'] ?? time()) - 600;
        return $f;
    });
    foreach (['running' => $runs, 'stopped' => $stops] as $how => $all) {
        foreach ($all as $what => [$label, $do, $says]) {
            $o = new HippoOpBench('hippo-advice', $label);
            try {
                $how === 'running' && $o->up();
                $do($o);
                $states["$how: $what"] = $how === 'running' ? hippoAdviceRuns($o) : ['v' => 1, 'time' => time(), 'stopped' => true, 'op' => hippoOpState($GLOBALS['hippoPaths'])];
                $want["$how: $what"] = $says;
            } finally {
                $o->close();
                $GLOBALS['hippoBoot'] = $boot;
            }
        }
    }
    // a state that doesn't say what may be done, or says it in a word this page doesn't know: no yes
    $states['stopped: the answer is missing'] = ['op' => array_diff_key($states['stopped: nothing happened']['op'], ['begin' => 1])] + $states['stopped: nothing happened'];
    $want['stopped: the answer is missing'] = 'look | nobody-looked';
    $states['stopped: an answer this page does not know'] = ['op' => ['begin' => ['do' => 'brandnew']] + $states['stopped: nothing happened']['op']] + $states['stopped: nothing happened'];
    $want['stopped: an answer this page does not know'] = 'ask-first cannot-help none-needed | read-first';
    $tmp = hardeningTmp('hippo-advice-page');
    @mkdir($tmp, 0700, true);
    $page = hippoAdvicePage($tmp, $states);
    exec('rm -rf ' . escapeshellarg($tmp));
    require_once OFFICE_DIR . '/src/hippocrash-stopped.php';
    foreach ($states as $what => $state) {
        $n = isset($state['stopped'], $page[$what]) ? officeHippoStoppedNotice($state['op']) : null;         // the sixth place: the notice above every page while the array is stopped
        $page[$what] = ($page[$what] ?? []) + (isset($state['stopped']) ? ['notice' => $n === null ? [] : ["still_$n"]] : []);
    }
    getenv('HIPPO_SHOW') !== false && file_put_contents('/tmp/uso-op-suite-page.json', json_encode($page));
    if (isset($page['it said'])) {
        same('hippo advice: the page could be drawn', null, $page['it said'][0]);
        return;
    }
    same('hippo advice: the page drew every state', array_keys($states), array_keys($page));
    $advice = function (array $keys): array { $x = array_values(array_unique(array_intersect_key(HIPPO_SAYS, array_flip($keys)))); $x = in_array('never-format', $x, true) && in_array('start', $x, true) ? [...array_diff($x, ['start', 'never-format']), 'start-but-never-format'] : (in_array('start-with-care', $x, true) ? array_values(array_diff($x, ['start'])) : $x); sort($x); return $x; };
    $missing = array_filter(array_keys(HIPPO_SAYS), fn (string $k): bool => !isset(json_decode((string) file_get_contents(OFFICE_DIR . '/public/desks/hippocrash/lang/en.json'), true)[$k]));
    same('hippo advice: every sentence it goes by is one of the page\'s', [], array_values($missing));
    foreach (['en', 'de', 'it', 'fr', 'es'] as $l) {
        $texts = (array) json_decode((string) file_get_contents(OFFICE_DIR . "/public/desks/hippocrash/lang/$l.json"), true);
        same("hippo advice: what allows or forbids the start, word for word ($l)", array_map(fn (array $t): string|array => $t[$l], HIPPO_START), array_combine(array_keys(HIPPO_START), array_map(fn (string $k): string|array|null => $texts[$k] ?? null, array_keys(HIPPO_START))));
        same("hippo advice: … and every sentence about it is held there ($l)", [], array_values(array_diff(array_filter(array_keys($texts), fn (string $k): bool => preg_match('/^(?:op\.next\.(?!files|examine|parity)|still_(?!works|looks|open))/', $k) === 1), array_keys(HIPPO_START))));
    }
    $texts = (array) json_decode((string) file_get_contents(OFFICE_DIR . '/public/desks/hippocrash/lang/de.json'), true);
    foreach ($page as $what => $places) {
        $has = array_map(fn (array $k): string => implode(' ', $advice($k)), $places);
        $is = is_array($want[$what]) ? array_intersect_key($has, ['consult' => 1, 'record' => 1, 'table' => 1, 'sheet' => 1]) : $has;
        same("hippo advice: $what", is_array($want[$what]) ? array_replace(['consult' => '', 'record' => '', 'table' => '', 'sheet' => ''], $want[$what]) : array_combine(['table', 'notice'], explode(' | ', $want[$what] . (str_contains($want[$what], '|') ? '' : ' | '))), $is);
        $new = array_filter(array_unique(array_merge(...array_values($places))), fn (string $k): bool => preg_match('/^(?:board|op|sheet|bubble|still|file\.todo)[._]/', $k) === 1 && !isset(HIPPO_SAYS[$k]) && array_filter(HIPPO_QUIET, fn (string $q): bool => $q === $k || str_ends_with($q, '.') && str_starts_with($k, $q)) === []);
        same("hippo advice: $what: every sentence there has its place above: it advises something, or nothing", [], array_values($new));
        $sends = fn (array $k): array => array_values(array_filter($k, fn (string $x): bool => preg_match('/^(?:board|op|file)\./', $x) === 1 && $x !== 'board.forum' && str_contains((string) json_encode($texts[$x] ?? ''), 'Unraid-Forum')));
        same("hippo advice: $what: where a sentence sends to the forum there is the button", [], array_values(array_filter(array_keys($places), fn (string $at): bool => in_array($at, ['consult', 'record', 'table'], true) && $sends($places[$at]) !== [] && !in_array('board.forum', $places[$at], true))));
        $all = array_unique(explode(' ', implode(' ', $has)));
        same("hippo advice: $what: nothing contradicts anything else", [], array_values(array_filter(HIPPO_NEVER, fn (array $p): bool => !array_diff($p, $all))));
    }
    $forum = array_filter($page, fn (array $x): bool => in_array('sheet.ask', $x['sheet'] ?? [], true));
    same('hippo advice: where the sheet says «write nothing back, ask in the forum», it says so right at the disk\'s commands too', [], array_keys(array_filter($forum, fn (array $x): bool => !in_array('sheet.ask', $x['at_disk'] ?? [], true))));
    check('hippo advice: … and there are such sheets', count($forum) >= 2, (string) count($forum));
    $errors = $page['running: its table is gone, and it has read errors'];
    same('hippo advice: read errors beside a lost table: both boards, in the consulting hours and on the operating table', [true, true], [in_array('board.reads', $errors['consult'], true), in_array('board.reads', $errors['table'], true)]);
    // … and what the reception says: the disk by its name, and what it is; quiet where nothing is wrong
    $first = fn (string $what): array => array_values(array_intersect($page["running: $what"]['reception'] ?? [], ['bubble.ok', 'bubble.back', 'case.table_gone', 'case.table_lag']));
    same('hippo advice: the reception: nothing · which disk, and that its table is gone · it is back', [['bubble.ok'], ['case.table_gone'], ['bubble.back']], [$first('nothing happened'), $first('its table is gone'), $first('operated, and it is back')]);
}

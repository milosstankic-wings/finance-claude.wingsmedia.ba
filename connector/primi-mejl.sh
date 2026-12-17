#!/bin/sh
# Prosljeđivač na cPanel-u predaje poruku ovdje (pipe); snima se u folder koji aplikacija čita (MAIL_INGEST_MAILDIR_ROOT).
# Ne ispisuje ništa: ispis bi pošiljaocu vratio poruku o grešci. Izlaz 75 znači „pokušaj ponovo kasnije“.
umask 077
d="$(dirname "$0")/../storage/app/mail/$1/$2"
mkdir -p "$d/tmp" "$d/new" 2>/dev/null || exit 75
f="$(date +%s).$$"
cat > "$d/tmp/$f" 2>/dev/null && mv "$d/tmp/$f" "$d/new/$f" 2>/dev/null || exit 75
exit 0

#!/usr/bin/env bash
# =============================================================================
# vzdump-healthchecks.sh — Avvisa healthchecks.io dell'esito dei backup vzdump
#
# Sul Proxmox di casa, in /usr/local/bin/. Non lo lancia un timer: e' lo
# "script hook" di vzdump, impostato per tutti i backup in /etc/vzdump.conf
# ("script: /usr/local/bin/vzdump-healthchecks.sh"). vzdump lo chiama a ogni
# fase, con la fase come primo argomento. Installazione: docs/backup-casa.md.
#
# Un controllo su healthchecks.io per ogni storage di destinazione, cioe' per
# ogni lavoro: "dati" (l'SSD, ogni notte) e "usbBackup" (il Toshiba, la
# domenica). Gli indirizzi stanno in /etc/default/vzdump-healthchecks, fuori
# dal repository:
#   AVVISO_URL_dati=https://hc-ping.com/...
#   AVVISO_URL_usbBackup=https://hc-ping.com/...
# Un backup verso uno storage senza indirizzo (per esempio "local") non avvisa.
#
#   job-start     -> /start
#   backup-abort  -> annota il guest fallito (vzdump continua con gli altri)
#   job-end       -> successo, oppure /fail se un guest e' fallito
#   job-abort     -> /fail
#
# Esce sempre con 0: un problema dell'avviso non deve fermare il backup.
# =============================================================================
set -uo pipefail

FASE="${1:-}"
[[ -r /etc/default/vzdump-healthchecks ]] && . /etc/default/vzdump-healthchecks

STORAGE="${STOREID:-}"
var="AVVISO_URL_${STORAGE//[^A-Za-z0-9_]/_}"
URL="${!var:-}"
[[ -n "$STORAGE" && -n "$URL" ]] || exit 0

# Guest falliti durante il lavoro in corso, uno per riga
FALLITI="/run/vzdump-healthchecks-${STORAGE}.falliti"

avvisa() {
  curl -fsS -m 10 --retry 3 -o /dev/null --data-raw "${2:-}" "$URL$1" || true
}

case "$FASE" in
  job-start)
    rm -f "$FALLITI"
    avvisa /start
    ;;
  backup-abort)
    echo "${3:-?}" >> "$FALLITI"
    ;;
  job-end)
    if [[ -s "$FALLITI" ]]; then
      avvisa /fail "Backup non riusciti: $(tr '\n' ' ' < "$FALLITI")"
    else
      avvisa ""
    fi
    rm -f "$FALLITI"
    ;;
  job-abort)
    avvisa /fail "Lavoro vzdump interrotto"
    rm -f "$FALLITI"
    ;;
esac
exit 0

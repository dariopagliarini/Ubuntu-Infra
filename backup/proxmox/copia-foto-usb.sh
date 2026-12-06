#!/usr/bin/env bash
# =============================================================================
# copia-foto-usb.sh — Seconda copia delle foto, dall'SSD al disco Toshiba
#
# Sul Proxmox di casa (non nel container), in /usr/local/bin/, lanciato ogni
# giorno da copia-foto-usb.timer. Installazione: docs/backup-casa.md.
#
# Le foto stanno sull'SSD in $FOTO. Questo script le salva con restic
# nell'archivio $RESTIC_REPOSITORY sul disco USB Toshiba: un altro disco
# fisico, con le versioni. Una foto cancellata o rovinata sull'SSD resta
# recuperabile per anni: 14 giornaliere, 8 settimanali, 24 mensili, 10 annuali.
# Se nulla e' cambiato, restic non scrive quasi niente.
#
# Gira sul Proxmox e non nel container 105 apposta: se il Toshiba fosse
# staccato, un mount point nel container gli impedirebbe di avviarsi, e si
# fermerebbe anche il backup della VPS.
# La prima settimana del mese verifica anche l'integrita' dell'archivio.
# =============================================================================
set -euo pipefail

FOTO="/mnt/dati/backup/foto"
export RESTIC_REPOSITORY="/mnt/usb/restic-foto"
export RESTIC_PASSWORD_FILE="/root/.restic-password-foto"

log() { echo "[$(date '+%F %T')] $*"; }
ERRORI=0
fail() { log "ERRORE: $*"; ERRORI=$((ERRORI + 1)); }

# Senza i dischi montati si salverebbe "niente", o si scriverebbe sul disco
# di sistema al posto del Toshiba
mountpoint -q /mnt/dati || { log "ERRORE: l'SSD non e' montato su /mnt/dati"; exit 1; }
mountpoint -q /mnt/usb  || { log "ERRORE: il Toshiba non e' montato su /mnt/usb"; exit 1; }
[[ -d "$FOTO" ]]        || { log "ERRORE: cartella $FOTO non trovata"; exit 1; }

log "Copia delle foto sul Toshiba"
if restic backup --host proxmox --tag foto "$FOTO"; then
  log "  OK"
else
  fail "restic backup non riuscito"
fi

log "Pulizia delle versioni vecchie"
restic forget --host proxmox --tag foto \
  --keep-daily 14 --keep-weekly 8 --keep-monthly 24 --keep-yearly 10 --prune \
  || fail "restic forget non riuscito"

if (( 10#$(date +%d) <= 7 )) && [[ $(date +%u) == 7 ]]; then
  log "Verifica dell'archivio (prima domenica del mese)"
  restic check || fail "restic check ha trovato problemi"
fi

log "Spazio sul Toshiba: $(df -h /mnt/usb | awk 'NR==2 {print $4 " liberi su " $2}')"
if (( ERRORI > 0 )); then
  log "Terminato con $ERRORI errori"
  exit 1
fi
log "Completato"

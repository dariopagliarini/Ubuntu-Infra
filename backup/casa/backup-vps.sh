#!/usr/bin/env bash
# =============================================================================
# backup-vps.sh — Copia a casa dei backup della VPS, con la storia
#
# Nel container 105 "backup" del Proxmox di casa, in /usr/local/bin/, lanciato
# ogni notte da backup-vps.timer (in questa cartella). Installazione e
# ripristino: docs/backup-casa.md.
#
# 1. rsync scarica /opt/backups della VPS in $SPECCHIO (stessi 7 giorni che
#    tiene la VPS). La chiave SSH puo' solo leggere quella cartella: sulla VPS
#    e' forzata a "rrsync -ro /opt/backups/". Una VPS violata non puo'
#    raggiungere questo container, ne' cancellare i backup gia' qui.
# 2. restic salva lo specchio nell'archivio $RESTIC_REPOSITORY, cifrato e con
#    le versioni: 7 giornaliere, 4 settimanali, 12 mensili.
# 3. Controlla che sulla VPS l'ultimo backup sia riuscito e recente: se il
#    backup della VPS si ferma, qui ce ne si accorge.
# La domenica verifica anche l'integrita' dell'archivio (restic check).
#
# Esce con errore (e systemd lo segna come fallito) se qualcosa non va.
# =============================================================================
set -euo pipefail
# restic e rest-server stanno in /usr/local/bin, che "pct enter" non mette nel PATH
export PATH="/usr/local/sbin:/usr/local/bin:$PATH"

VPS="homebackup@festewebapp.ddnsfree.com"
CHIAVE="/root/.ssh/vps-backup"
SPECCHIO="/backup/vps-specchio"
export RESTIC_REPOSITORY="/backup/restic"
export RESTIC_PASSWORD_FILE="/root/.restic-password"

# Oltre quante ore l'ultimo backup della VPS e' "vecchio"
MAX_ORE=36

# Avviso su healthchecks.io: l'indirizzo del controllo sta in
# /etc/default/backup-vps (AVVISO_URL=https://hc-ping.com/...), fuori dal
# repository. Senza quel file, nessun avviso.
AVVISO_URL=""
[[ -r /etc/default/backup-vps ]] && . /etc/default/backup-vps

ERRORI=0
log() { echo "[$(date '+%F %T')] $*"; }
fail() { log "ERRORE: $*"; ERRORI=$((ERRORI + 1)); }

avvisa() {
  [[ -n "$AVVISO_URL" ]] || return 0
  curl -fsS -m 10 --retry 3 -o /dev/null "$AVVISO_URL$1" || true
}

# All'inizio "/start", alla fine il codice di uscita (0 = tutto bene), anche
# se lo script si ferma prima del previsto
avvisa /start
trap 'avvisa "/$?"' EXIT
mkdir -p "$SPECCHIO"

# 1. Scarico dalla VPS -------------------------------------------------------
log "Scarico i backup dalla VPS"
if rsync -a --delete \
    -e "ssh -i $CHIAVE -o BatchMode=yes -o ConnectTimeout=30" \
    "$VPS:./" "$SPECCHIO/"; then
  log "  OK ($(du -sh "$SPECCHIO" | cut -f1))"
else
  fail "scarico dalla VPS non riuscito"
fi

# 2. Controllo dell'ultimo backup della VPS ----------------------------------
ultimo=$(find "$SPECCHIO" -mindepth 1 -maxdepth 1 -type d | sort | tail -n 1)
if [[ -z "$ultimo" ]]; then
  fail "nessun backup della VPS nello specchio"
elif [[ ! -f "$ultimo/.completato" ]]; then
  fail "l'ultimo backup della VPS ($(basename "$ultimo")) non e' completo"
else
  ore=$(( ( $(date +%s) - $(stat -c %Y "$ultimo/.completato") ) / 3600 ))
  if (( ore > MAX_ORE )); then
    fail "l'ultimo backup della VPS ha $ore ore: il backup notturno sulla VPS non gira"
  else
    log "Ultimo backup della VPS: $(basename "$ultimo"), $ore ore fa"
  fi
fi

# 3. Archivio restic ---------------------------------------------------------
# Anche se lo scarico e' fallito: salva quello che c'e' (restic non duplica)
log "Salvataggio nell'archivio restic"
if restic backup --host casa --tag vps "$SPECCHIO"; then
  log "  OK"
else
  fail "restic backup non riuscito"
fi

log "Pulizia delle versioni vecchie"
if ! restic forget --host casa --tag vps \
    --keep-daily 7 --keep-weekly 4 --keep-monthly 12 --prune; then
  fail "restic forget non riuscito"
fi

if [[ $(date +%u) == 7 ]]; then
  log "Verifica dell'archivio (domenica)"
  restic check || fail "restic check ha trovato problemi"
fi

log "Spazio sul disco dei backup: $(df -h /backup | awk 'NR==2 {print $4 " liberi su " $2}')"

if (( ERRORI > 0 )); then
  log "Terminato con $ERRORI errori"
  exit 1
fi
log "Completato"

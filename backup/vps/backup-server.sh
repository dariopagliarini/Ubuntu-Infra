#!/usr/bin/env bash
# =============================================================================
# backup-server.sh — Backup di database MariaDB, file WordPress e volumi Docker
#
# Sulla VPS in /usr/local/bin/backup-server.sh, lanciato ogni notte dal timer
# systemd backup-server.timer (in questa cartella). Installazione e ripristino:
# docs/backup-casa.md.
#
# Crea una cartella datata in $BACKUP_ROOT con:
#   <container>.sql.gz        dump completo di ogni database
#   wordpress-files.tar.gz    file di WordPress (plugin, temi, upload),
#                             senza le cartelle in WP_EXCLUDE
#   vol_<nome>.tar.gz         contenuto dei volumi Docker indicati
#   .completato               solo se tutto e' andato bene: il server di casa
#                             lo controlla per accorgersi dei backup mancati
# Elimina i backup piu' vecchi di $RETENTION_DAYS giorni: la storia lunga la
# tiene il server di casa, che li scarica ogni notte (utente $BACKUP_GROUP, in
# sola lettura).
#
# I .gz sono fatti con "gzip --rsyncable": un file che cambia poco produce un
# .gz che cambia poco, e restic a casa salva solo le differenze.
#
# RIPRISTINO (promemoria):
#   Database:  gunzip -c paglias_db.sql.gz | docker exec -i paglias_db \
#                sh -c 'MYSQL_PWD="${MARIADB_ROOT_PASSWORD:-$MYSQL_ROOT_PASSWORD}" mariadb -uroot'
#   Volume:    docker run --rm -v NOME_VOLUME:/data -v "$PWD":/backup alpine \
#                sh -c 'cd /data && tar xzf /backup/vol_NOME_VOLUME.tar.gz'
#   File WP:   tar xzf wordpress-files.tar.gz -C /opt/paglias-site
# =============================================================================
set -euo pipefail

# ---------------------------- CONFIGURAZIONE --------------------------------
BACKUP_ROOT="/opt/backups"
RETENTION_DAYS=7

# Gruppo che puo' leggere i backup (l'utente che li scarica da casa);
# se il gruppo non esiste, i backup restano leggibili solo da root
BACKUP_GROUP="homebackup"

# Container MariaDB da cui fare il dump
DB_CONTAINERS=("paglias_db" "feste_online_db")

# Cartella (bind mount) con i file di WordPress; lasciare vuoto per saltare
WP_PATH="/opt/paglias-site/wordpress"

# Sottocartelle di WP_PATH da non archiviare:
#   tmp                 file personali grandi, non fanno parte del sito
#   wp-content/backups  i backup Akeeba (GB, e il database c'e' gia' qui)
#   wp-content/cache, wp-content/upgrade  si rigenerano da soli
WP_EXCLUDE=("tmp" "wp-content/backups" "wp-content/cache" "wp-content/upgrade")

# Volumi Docker da archiviare (piccoli ma importanti)
VOLUMES=("feste_dataprotection" "webfeste_letsencrypt" "portainer_data")

# Destinazione remota rclone, es. "dropbox:Backup/ubuntu-ionos"; vuoto = nessuna
RCLONE_REMOTE=""

# Avviso su healthchecks.io: l'indirizzo del controllo sta in
# /etc/default/backup-server (AVVISO_URL=https://hc-ping.com/...), fuori dal
# repository. Senza quel file, nessun avviso.
AVVISO_URL=""
[[ -r /etc/default/backup-server ]] && . /etc/default/backup-server
# ---------------------------------------------------------------------------

STAMP=$(date +%Y-%m-%d_%H%M)
DEST="$BACKUP_ROOT/$STAMP"
ERRORS=0

log() { echo "[$(date '+%F %T')] $*"; }
fail() { log "ERRORE: $*"; ERRORS=$((ERRORS + 1)); }

avvisa() {
  [[ -n "$AVVISO_URL" ]] || return 0
  curl -fsS -m 10 --retry 3 -o /dev/null "$AVVISO_URL$1" || true
}

# All'inizio "/start", alla fine il codice di uscita (0 = tutto bene), anche
# se lo script si ferma prima del previsto
avvisa /start
trap 'avvisa "/$?"' EXIT

umask 027
mkdir -p "$DEST"
log "Inizio backup in $DEST"

# 1. Dump dei database -------------------------------------------------------
for c in "${DB_CONTAINERS[@]}"; do
  out="$DEST/$c.sql.gz"
  log "Dump database: $c"
  if docker exec "$c" sh -c \
      'MYSQL_PWD="${MARIADB_ROOT_PASSWORD:-$MYSQL_ROOT_PASSWORD}" exec mariadb-dump -uroot \
         --all-databases --single-transaction --routines --events' \
      | gzip --rsyncable > "$out"; then
    # Un dump completo termina sempre con "Dump completed"
    if gunzip -c "$out" | tail -n 1 | grep -q "Dump completed"; then
      log "  OK ($(du -h "$out" | cut -f1))"
    else
      fail "dump di $c incompleto"
    fi
  else
    fail "dump di $c non riuscito"
  fi
done

# 2. File di WordPress -------------------------------------------------------
if [[ -n "$WP_PATH" ]]; then
  if [[ -d "$WP_PATH" ]]; then
    log "Archivio file WordPress: $WP_PATH"
    wp_dir=$(basename "$WP_PATH")
    excludes=()
    for e in "${WP_EXCLUDE[@]}"; do
      excludes+=("--exclude=$wp_dir/$e")
    done
    # tar esce con 1 se un file cambia mentre lo legge (un log, la cache di
    # un plugin): l'archivio e' comunque valido, basta un avviso
    rc=0
    tar -c -I 'gzip --rsyncable' -f "$DEST/wordpress-files.tar.gz" \
        "${excludes[@]}" -C "$(dirname "$WP_PATH")" "$wp_dir" || rc=$?
    if (( rc == 0 )); then
      log "  OK ($(du -h "$DEST/wordpress-files.tar.gz" | cut -f1))"
    elif (( rc == 1 )); then
      log "  OK, con file cambiati durante la lettura ($(du -h "$DEST/wordpress-files.tar.gz" | cut -f1))"
    else
      fail "archivio file WordPress non riuscito"
    fi
  else
    fail "cartella WordPress $WP_PATH non trovata"
  fi
fi

# 3. Volumi Docker -----------------------------------------------------------
for v in "${VOLUMES[@]}"; do
  if ! docker volume inspect "$v" >/dev/null 2>&1; then
    fail "volume $v non trovato"
    continue
  fi
  log "Archivio volume: $v"
  if docker run --rm -v "$v":/data:ro -v "$DEST":/backup alpine \
      tar czf "/backup/vol_$v.tar.gz" -C /data .; then
    log "  OK ($(du -h "$DEST/vol_$v.tar.gz" | cut -f1))"
  else
    fail "archivio volume $v non riuscito"
  fi
done

# 4. Copia remota (opzionale) ------------------------------------------------
if [[ -n "$RCLONE_REMOTE" ]]; then
  log "Copia remota su $RCLONE_REMOTE/$STAMP"
  if rclone copy "$DEST" "$RCLONE_REMOTE/$STAMP"; then
    rclone delete "$RCLONE_REMOTE" --min-age "${RETENTION_DAYS}d" || true
    rclone rmdirs "$RCLONE_REMOTE" --leave-root || true
    log "  OK"
  else
    fail "copia remota non riuscita"
  fi
fi

# 5. Pulizia backup locali vecchi --------------------------------------------
find "$BACKUP_ROOT" -mindepth 1 -maxdepth 1 -type d -mtime +"$RETENTION_DAYS" \
  -exec rm -rf {} +

# 6. Permessi: root scrive, il gruppo $BACKUP_GROUP legge, gli altri niente --
# (i file dei volumi li crea il container alpine, con permessi suoi)
if getent group "$BACKUP_GROUP" >/dev/null; then
  chown -R root:"$BACKUP_GROUP" "$BACKUP_ROOT"
  chmod -R u=rwX,g=rX,o= "$BACKUP_ROOT"
else
  chown -R root:root "$BACKUP_ROOT"
  chmod -R u=rwX,go= "$BACKUP_ROOT"
fi

log "Spazio occupato dai backup: $(du -sh "$BACKUP_ROOT" | cut -f1)"
if (( ERRORS > 0 )); then
  log "Backup terminato con $ERRORS errori"
  exit 1
fi
touch "$DEST/.completato"
if getent group "$BACKUP_GROUP" >/dev/null; then
  chgrp "$BACKUP_GROUP" "$DEST/.completato"
fi
log "Backup completato"

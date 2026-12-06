# Backup automatici: VPS → server di casa

Ogni notte la VPS fa il backup di sé stessa, e il server Proxmox di casa se lo scarica e lo conserva con la storia. Akeeba resta per i backup "a mano" prima di un aggiornamento ([backup-restore.md](./backup-restore.md)).

```
VPS Ionos (UTC)                                   Proxmox di casa, container 105 "backup"
02:30  backup-server.sh  →  /opt/backups/<data>/   06:00 (ora italiana)  backup-vps.sh
       dump DB, file WordPress, volumi             rsync  →  /backup/vps-specchio
       tiene 7 giorni                              restic →  /backup/restic (7 giorni, 4 settimane, 12 mesi)
```

| Cosa | Dove |
|---|---|
| Script e timer della VPS | [`backup/vps/`](../backup/vps/) → sulla VPS in `/usr/local/bin/` e `/etc/systemd/system/` |
| Script e timer di casa | [`backup/casa/`](../backup/casa/) → nel container 105, stesse cartelle |
| Disco dei backup a casa | SSD Samsung 860 EVO 1 TB via USB, etichetta `dati`, montato sul Proxmox in `/mnt/dati`; la cartella `/mnt/dati/backup` è `/backup` nel container 105 |
| Password dell'archivio restic | `/root/.restic-password` nel container 105, **e in 1Password** ("restic backup casa") |
| Fotografie | sull'SSD in `/mnt/dati/backup/foto`, seconda copia sul Toshiba: vedi [Fotografie](#fotografie) |
| Secondo disco | Toshiba 320 GB via USB, montato sul Proxmox in `/mnt/usb` (per UUID in `/etc/fstab`) |

**Prese USB: l'SSD va sulla USB 3, il Toshiba sulla USB-C.** I due dischi hanno lo stesso adattatore JMicron (`152d:0583`, anche lo stesso numero di serie). Il 2026-12-06 sono stati provati invertiti: sulla USB 3 il Toshiba non risponde e il sistema lo mette fuori uso (`Device offlined` in `dmesg`). Disattivare UAS (`usb_storage quirks=152d:0583:u`) non serve: vale per entrambi gli adattatori, e senza UAS è l'SSD a non funzionare sulla USB 3.

## Cosa c'è in ogni backup della VPS

| File | Contenuto |
|---|---|
| `paglias_db.sql.gz`, `feste_online_db.sql.gz` | dump completo dei database (`--all-databases`) |
| `wordpress-files.tar.gz` | `/opt/paglias-site/wordpress`, **senza** `tmp`, `wp-content/backups` (Akeeba), `wp-content/cache`, `wp-content/upgrade` |
| `vol_portainer_data.tar.gz`, `vol_webfeste_letsencrypt.tar.gz`, `vol_feste_dataprotection.tar.gz` | volumi Docker |
| `.completato` | c'è solo se il backup è riuscito tutto |

I dump di BlazorFeste che il server della festa deposita sulla VPS (`feste-backup-ssh`, utente `festebackup`) sono un'altra cosa: non passano di qui.

## Perché è fatto così

- **È casa che scarica, non la VPS che manda.** La VPS non ha nessuna chiave per entrare a casa: se venisse violata, non potrebbe raggiungere né cancellare i backup di casa.
- **La chiave di casa può solo leggere `/opt/backups`.** Sulla VPS l'utente `homebackup` ha la chiave forzata a `rrsync -ro /opt/backups/`: niente shell, niente scrittura, nessun'altra cartella. Stesso schema di `festebackup`.
- **restic** tiene le versioni cifrate e salva solo le differenze. I `.gz` sono fatti con `gzip --rsyncable` apposta, altrimenti ogni giorno sembrerebbero file nuovi.
- **Il controllo dei backup mancati sta a casa.** Se il backup notturno sulla VPS si ferma, `backup-vps.sh` se ne accorge (manca `.completato`, o l'ultimo backup ha più di 36 ore) e finisce con errore.

## Installazione

### 1. Sulla VPS

Da PowerShell, nella cartella del repository:

```powershell
scp backup\vps\backup-server.sh backup\vps\backup-server.service backup\vps\backup-server.timer vps:/root/
```

Poi `ssh vps` e:

```bash
cp -n /usr/local/bin/backup-server.sh /usr/local/bin/backup-server.sh.orig
install -m 755 /root/backup-server.sh /usr/local/bin/backup-server.sh
install -m 644 /root/backup-server.service /root/backup-server.timer /etc/systemd/system/
rm /root/backup-server.sh /root/backup-server.service /root/backup-server.timer

useradd --system --home-dir /srv/home-backup --create-home --shell /bin/bash homebackup
install -d -m 700 -o homebackup -g homebackup /srv/home-backup/.ssh

systemctl daemon-reload
systemctl start backup-server.service
journalctl -u backup-server.service -n 30 --no-pager
systemctl enable --now backup-server.timer
systemctl list-timers backup-server.timer
```

Il primo backup dura un paio di minuti. Nel log ogni voce deve dire `OK`, e alla fine `Backup completato`.

### 2. Nel container 105

Dalla shell del Proxmox, una volta sola: ora italiana, lingua, pacchetti.

```bash
pct exec 105 -- bash -c "ln -sf /usr/share/zoneinfo/Europe/Rome /etc/localtime && echo Europe/Rome > /etc/timezone && sed -i 's/^# *en_US.UTF-8/en_US.UTF-8/' /etc/locale.gen && locale-gen && apt -y install rsync curl"
```

Gli script arrivano dal PC al Proxmox e da lì nel container:

```powershell
scp backup\casa\backup-vps.sh backup\casa\backup-vps.service backup\casa\backup-vps.timer root@192.168.32.2:/root/
```

```bash
pct push 105 /root/backup-vps.sh /usr/local/bin/backup-vps.sh --perms 755
pct push 105 /root/backup-vps.service /etc/systemd/system/backup-vps.service
pct push 105 /root/backup-vps.timer /etc/systemd/system/backup-vps.timer
rm /root/backup-vps.sh /root/backup-vps.service /root/backup-vps.timer
```

Poi si entra nel container (`pct enter 105`) e si crea la chiave per la VPS:

```bash
ssh-keygen -t ed25519 -N "" -C backup@casa -f /root/.ssh/vps-backup
cat /root/.ssh/vps-backup.pub
```

### 3. Autorizzare la chiave sulla VPS

Sulla VPS, con la riga stampata da `cat` al posto di `ssh-ed25519 AAAA... backup@casa`:

```bash
echo 'restrict,command="/usr/bin/rrsync -ro /opt/backups/" ssh-ed25519 AAAA... backup@casa' > /srv/home-backup/.ssh/authorized_keys
chown homebackup:homebackup /srv/home-backup/.ssh/authorized_keys
chmod 600 /srv/home-backup/.ssh/authorized_keys
```

### 4. Primo collegamento e archivio restic

Nel container 105:

```bash
ssh -i /root/.ssh/vps-backup homebackup@festewebapp.ddnsfree.com
```

Chiede di confermare l'impronta della VPS: deve essere `SHA256:Sjel0CDV1H8akMJKafLN+9CvTV9q/bYBXSBOitIjbE8`. Dopo il `yes` il collegamento si chiude da solo con un errore di `rrsync`: è giusto, quella chiave non apre una shell.

```bash
head -c 32 /dev/urandom | base64 > /root/.restic-password
chmod 600 /root/.restic-password
cat /root/.restic-password
RESTIC_PASSWORD_FILE=/root/.restic-password restic init -r /backup/restic
```

**La password stampata da `cat` va salvata subito in 1Password** (es. "restic backup casa"). Senza, l'archivio non si può più aprire: se il container 105 va perso, la password se ne va con lui.

### 5. Prima copia e timer

```bash
systemctl daemon-reload
systemctl start backup-vps.service
journalctl -u backup-vps.service -n 40 --no-pager
systemctl enable --now backup-vps.timer
systemctl list-timers backup-vps.timer
```

## Controllare che funzioni

Nel container 105 (`pct enter 105`):

```bash
systemctl status backup-vps.service --no-pager
journalctl -u backup-vps.service --since "2 days ago" --no-pager | grep -E 'ERRORE|Completato|Ultimo backup'
RESTIC_PASSWORD_FILE=/root/.restic-password restic -r /backup/restic snapshots
```

Sulla VPS:

```bash
journalctl -u backup-server.service --since yesterday --no-pager | tail -n 15
ls -la /opt/backups
```

## Avvisi con healthchecks.io

I tre script avvisano [healthchecks.io](https://healthchecks.io) (piano gratuito), che manda una mail se un backup fallisce **o se non arriva proprio**: macchina spenta, timer fermo, disco staccato.

| Controllo su healthchecks.io | Script | Orario atteso (Schedule → Cron) | Fuso | Tolleranza (Grace) |
|---|---|---|---|---|
| `vps-backup` | `backup-server.sh` sulla VPS | `30 2 * * *` | UTC | 1 ora |
| `casa-backup-vps` | `backup-vps.sh` nel container 105 | `0 6 * * *` | Europe/Rome | 1 ora |
| `casa-foto-toshiba` | `copia-foto-usb.sh` sul Proxmox | `0 7 * * *` | Europe/Rome | 1 ora |

Ogni script, all'inizio, chiama `<indirizzo>/start`. Alla fine chiama `<indirizzo>/<codice di uscita>`: 0 se è andato tutto bene, un altro numero se c'è stato un errore. Lo fa anche quando lo script si ferma prima del previsto. healthchecks.io avvisa quando arriva un codice diverso da 0, oppure quando oltre l'orario e la tolleranza non arriva niente.

L'indirizzo di ogni controllo (`https://hc-ping.com/<uuid>`) non sta nel repository: chi lo conosce può segnare il backup come riuscito. Sta in un file su ogni macchina, letto dallo script:

| Macchina | File |
|---|---|
| VPS | `/etc/default/backup-server` |
| Container 105 | `/etc/default/backup-vps` |
| Proxmox | `/etc/default/copia-foto-usb` |

Il file contiene una riga, per esempio `AVVISO_URL=https://hc-ping.com/1234abcd-...`. Senza il file lo script funziona lo stesso, ma non avvisa.

### Backup vzdump del Proxmox

Anche i due lavori vzdump avvisano healthchecks.io, con lo script [`vzdump-healthchecks.sh`](../backup/proxmox/vzdump-healthchecks.sh). Non lo lancia un timer: è lo "script hook" di vzdump, impostato in `/etc/vzdump.conf` per tutti i backup. vzdump lo chiama all'inizio e alla fine del lavoro, e per ogni guest. Il lavoro risulta fallito anche se si blocca un solo guest.

| Controllo su healthchecks.io | Lavoro | Cron | Fuso | Grace |
|---|---|---|---|---|
| `proxmox-vzdump-ssd` | ogni notte sullo storage `dati` | `0 2 * * *` | Europe/Rome | 1 ora |
| `proxmox-vzdump-toshiba` | la domenica sullo storage `usbBackup` | `0 4 * * 0` | Europe/Rome | 1 ora |

Lo script capisce quale lavoro sta girando dallo storage di destinazione. Gli indirizzi stanno in `/etc/default/vzdump-healthchecks` sul Proxmox:

```bash
AVVISO_URL_dati=https://hc-ping.com/...
AVVISO_URL_usbBackup=https://hc-ping.com/...
```

Un backup fatto a mano verso uno di questi due storage avvisa anche lui, ed è innocuo. Uno verso altri storage, per esempio `local`, non avvisa.

Installazione, sulla shell del Proxmox, dopo aver copiato lo script in `/root` con `scp`:

```bash
install -m 755 /root/vzdump-healthchecks.sh /usr/local/bin/
grep -q '^script:' /etc/vzdump.conf || echo 'script: /usr/local/bin/vzdump-healthchecks.sh' >> /etc/vzdump.conf
# prova senza fare un backup: segna "iniziato" e "riuscito" sui due controlli
for s in dati usbBackup; do
  STOREID=$s /usr/local/bin/vzdump-healthchecks.sh job-start
  STOREID=$s /usr/local/bin/vzdump-healthchecks.sh job-end
done
```

Il sistema di notifiche di Proxmox (Datacenter → Notifications) resta com'è. Di suo manda le mail a `root@pam` attraverso il server di posta locale. Con healthchecks.io gli avvisi arrivano tutti nello stesso posto, ed è segnalato anche un backup che non parte proprio.

## Ripristino

Dal container 105, si estrae una versione dall'archivio:

```bash
export RESTIC_REPOSITORY=/backup/restic RESTIC_PASSWORD_FILE=/root/.restic-password
restic snapshots                                    # elenco delle versioni
restic ls latest | grep paglias_db                  # cosa c'è dentro
restic restore latest --target /backup/ripristino   # oppure un ID al posto di latest
```

In `/backup/ripristino/backup/vps-specchio/<data>/` ci sono i file del backup di quel giorno: si copiano sulla VPS (o su una VPS nuova) e si ripristinano coi comandi scritti in testa a [`backup-server.sh`](../backup/vps/backup-server.sh). La cartella `/backup/ripristino` si cancella alla fine.

## Fotografie

Le fotografie personali stanno sul server di casa, non su un PC (quello in uso è del lavoro) e non sulla VPS:

| Copia | Dove | Come |
|---|---|---|
| Originale | SSD, `/mnt/dati/backup/foto` sul Proxmox (`/backup/foto` nel container 105) | ci si copiano i file a mano |
| Seconda copia, con le versioni | disco USB Toshiba, archivio restic `/mnt/usb/restic-foto` | `copia-foto-usb.sh` sul **Proxmox**, ogni giorno alle 07:00 |

Versioni tenute: 14 giornaliere, 8 settimanali, 24 mensili, 10 annuali. La password dell'archivio è in `/root/.restic-password-foto` sul Proxmox (e nel container 105) e in 1Password ("restic foto").

Lo script gira sul Proxmox e non nel container apposta: con il Toshiba come mount point del container, un disco staccato impedirebbe al container di partire, e si fermerebbe anche il backup della VPS.

Manca ancora una copia **fuori casa**: SSD e Toshiba stanno nella stessa stanza.

### Installazione (fatta il 2026-12-06)

Script e unità in [`backup/proxmox/`](../backup/proxmox/), copiati sul Proxmox con `scp`. Sulla shell del Proxmox:

```bash
pct pull 105 /usr/local/bin/restic /usr/local/bin/restic && chmod 755 /usr/local/bin/restic
pct pull 105 /root/.restic-password-foto /root/.restic-password-foto && chmod 600 /root/.restic-password-foto
install -m 755 /root/copia-foto-usb.sh /usr/local/bin/copia-foto-usb.sh
install -m 644 /root/copia-foto-usb.service /root/copia-foto-usb.timer /etc/systemd/system/
restic init -r /mnt/usb/restic-foto --password-file /root/.restic-password-foto
systemctl daemon-reload && systemctl enable --now copia-foto-usb.timer
```

### Controllare e ripristinare

Sul Proxmox:

```bash
journalctl -u copia-foto-usb.service --since "2 days ago" --no-pager | grep -E 'ERRORE|Completato'
restic -r /mnt/usb/restic-foto --password-file /root/.restic-password-foto snapshots
restic -r /mnt/usb/restic-foto --password-file /root/.restic-password-foto restore latest --target /mnt/usb/ripristino --include /mnt/dati/backup/foto/NOME_FILE
```

### Da dove vengono

Le prime foto (3,8 GB, il 2026-12-06) erano nella cartella `wordpress/tmp` della VPS, usata anni fa per far scaricare file ad altri. Sono arrivate a casa senza passare dal PC: copiate sulla VPS in `/opt/backups/trasferimento` con un `SHA256SUMS`, scaricate nel container 105 con la chiave in sola lettura di `homebackup`, e verificate con `sha256sum -c`.

## Backup di VM e container del Proxmox

Due lavori vzdump (Datacenter → Backup, `/etc/pve/jobs.cfg`), tutti i guest (`all 1`), su due dischi diversi:

| Lavoro | Quando | Storage | Copie tenute |
|---|---|---|---|
| Giornaliero | ogni notte alle **02:00** | **`dati`** (l'SSD, `/mnt/dati/dump`) | `keep-daily=7, keep-weekly=4` |
| Settimanale | la domenica alle **04:00** | **`usbBackup`** (il Toshiba, `/mnt/usb/backup/dump`) | `keep-last=1` |

Il settimanale serve se si rompe l'SSD: senza, tutti i backup dei guest starebbero su un solo disco. Tiene una sola copia (circa 17 GB) per lasciare spazio alle foto sul Toshiba. Le due regole di pulizia non si disturbano, perché Proxmox applica quella di un lavoro solo ai backup sul suo storage.

Il lavoro settimanale si crea dalla shell del Proxmox:

```bash
pvesm set usbBackup --is_mountpoint /mnt/usb
pvesh create /cluster/backup --schedule "sun 04:00" --storage usbBackup --all 1 \
  --mode snapshot --compress zstd --prune-backups keep-last=1 \
  --comment "Copia settimanale sul Toshiba"
```

Entrambi gli storage sono registrati con `is_mountpoint`: se il disco non è montato, Proxmox non scrive i backup sul disco di sistema.

Fino al 2026-12-06 i backup andavano solo sul Toshiba, con due lavori sullo stesso storage: ogni notte e la domenica. La regola di pulizia di un lavoro vale per tutti i backup dello stesso guest sullo stesso storage, quindi quella della domenica (`keep-weekly=4`) cancellava i giornalieri della settimana. Inoltre la VM 100 pesa circa 13 GB a backup, e il Toshiba non avrebbe avuto spazio per tutte le copie. I backup vecchi rimasti sul Toshiba (dal 15 novembre al 5 dicembre) li cancella la prima esecuzione del settimanale, il 2026-12-13, con `keep-last=1`: a quel punto sull'SSD ci sono già 8 giornalieri.

I mount point del container 105 (`/backup` = `/mnt/dati/backup`) non entrano nel backup vzdump: viene salvato solo il container (sistema, script, chiavi, password restic).

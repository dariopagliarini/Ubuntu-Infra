# Backup & Restore — paglias.org (WordPress)

## Strumento di backup

**Akeeba Backup for WordPress**, plugin installato su WordPress. Genera archivi `.jpa` (nome tipo `site-paglias.org-AAAAMMGG-HHMMSScet-<random>.jpa`) salvati in:
```
wp-content/backups/
```
cioè sull'host `/opt/paglias-site/wordpress/wp-content/backups/` (verificato il 2026-12-05). Il percorso è configurabile nelle impostazioni del plugin, sezione "Output Directory": se un backup non si trova lì, controllare cosa c'è scritto in quel campo.

## Scaricare un backup sul PC

### Da PowerShell (nessuna configurazione)

L'alias `vps` in `~/.ssh/config` (utente `root`) usa la chiave nell'agente SSH di 1Password (vedi [networking.md](./networking.md#accesso-ssh)), quindi basta:

```powershell
scp "vps:/opt/paglias-site/wordpress/wp-content/backups/*.jpa" $HOME\Downloads\
```

1Password chiede conferma all'uso della chiave. È il metodo consigliato: la chiave privata non esce mai da 1Password.

## Accesso ai file: bind mount + WinSCP

Il volume di WordPress è stato convertito da **volume Docker named** a **bind mount**, per poter accedere ai file direttamente via SFTP con un client come WinSCP, senza container aggiuntivi né tunnel SSH manuali.

- **Path sull'host**: `/opt/paglias-site/wordpress`
- **Path nel container**: `/var/www/html`
- **Permessi**: proprietario `33:33` (UID/GID di `www-data`, usato dall'immagine `wordpress:php8.3-apache`)

### Configurazione WinSCP (portable)

WinSCP non legge `~/.ssh/config` né l'agente di 1Password: utente e chiave vanno impostati nel sito.

- Protocollo: **SFTP**, porta 22
- Host: `festewebapp.ddnsfree.com`
- Utente: `root` (se il campo è vuoto WinSCP lo chiede a ogni accesso)
- Password: vuota (il server accetta solo chiavi)
- Avanzate → SSH → Autenticazione → **File della chiave privata**: `vps-ionos-root.ppk` (vedi sotto)
- **Remote directory di default** (Avanzate → Ambiente → Cartelle):
  ```
  /opt/paglias-site/wordpress/wp-content/backups/
  ```
  così WinSCP apre già nella cartella dei backup.

#### Preparare la chiave `.ppk`

La chiave accettata dalla VPS è **"Dario IONOS"** (ED25519, `SHA256:VudJhn/4qgLpAnhUUTaA6D1FNy8+PgOP4FczbAd6Fvw`), conservata in 1Password. **Non** è `~/.ssh/id_ed25519`: quella viene rifiutata ("Il server ha rifiutato la chiave" / "No supported authentication methods available").

1. In 1Password, voce "Dario IONOS" → esporta la chiave privata in formato **OpenSSH**, **con una passphrase** (mai in chiaro: dà accesso root). Salvarla come `vps-ionos-root`, fuori da `~/.ssh` per non confonderla con `id_ed25519`.
2. Il file cifrato da 1Password usa un cifrario che WinSCP non conosce (errore *"unrecognised cipher name"*). Ricifrarlo con OpenSSH, che usa un cifrario compatibile:
   ```powershell
   ssh-keygen -p -f $HOME\Downloads\vps-ionos-root
   ```
   Chiede la passphrase attuale e la nuova (può essere la stessa).
3. In WinSCP selezionare il file come chiave privata e accettare la conversione in `vps-ionos-root.ppk` (resta protetto dalla passphrase).
4. Eliminare il file OpenSSH esportato (anche dal Cestino), tenere solo il `.ppk`.

**Passphrase all'accesso**: a ogni connessione WinSCP chiede una password. È la **passphrase scelta nell'esportazione da 1Password** (riusata uguale in `ssh-keygen -p`), non una password dell'utente `root` sul server. Procedura verificata il 2026-12-05: accesso riuscito.

## Procedura di ripristino WordPress via Akeeba (in ambiente Docker)

Procedura effettivamente usata per il ripristino di paglias.org nel container `paglias_wordpress` durante la migrazione da TopHost:

1. **Recuperare i file**: scaricare dal vecchio pannello Akeeba (o via WinSCP) l'ultimo archivio di backup (`.jpa`) e scaricare `kickstart.php` da akeeba.com (sezione download, gratuito, senza login).
2. **Portare i file sulla VPS**, via SCP dal PC Windows:
   ```powershell
   scp C:\percorso\site-backup.jpa root@IP-VPS:/tmp/
   scp C:\percorso\kickstart.php root@IP-VPS:/tmp/
   ```
3. **Copiare i file dentro il container** (nella webroot vera):
   ```bash
   docker cp /tmp/site-backup.jpa paglias_wordpress:/var/www/html/
   docker cp /tmp/kickstart.php paglias_wordpress:/var/www/html/
   ```
4. **Avviare Kickstart da browser**: aprire `https://<dominio-corrente>/kickstart.php`. Kickstart estrae l'archivio nella webroot, poi parte automaticamente **ANGIE** (installer guidato Akeeba).
5. **Durante ANGIE**: host database = `db` (nome del servizio nel docker-compose, **non** `localhost`), utente/password/nome database = quelli del file `.env` dello stack. Nell'ultimo step, impostare il **dominio finale corretto** (es. `paglias.org`) — ANGIE aggiorna automaticamente `siteurl`/`home` nel database, evitando un fix manuale successivo.
6. **Rimuovere `kickstart.php` e l'archivio `.jpa`** dalla webroot subito dopo il ripristino, per sicurezza:
   ```bash
   docker exec paglias_wordpress rm /var/www/html/kickstart.php /var/www/html/site-backup.jpa
   ```

### Passaggio da rifare dopo OGNI ripristino: fix del redirect loop dietro Traefik

Akeeba/ANGIE rigenera `wp-config.php` da zero a ogni ripristino, quindi va **riapplicata manualmente** questa modifica (altrimenti si presenta un loop `ERR_TOO_MANY_REDIRECTS`, perché WordPress non sa che la richiesta arriva già in HTTPS da Traefik):

```php
if (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https') {
    $_SERVER['HTTPS'] = 'on';
}
```
Va aggiunta prima della riga `/* That's all, stop editing! */`.

**Procedura per modificarla** (il container non ha un editor di testo installato):
```bash
# 1. Estrai il file dal container alla VPS
docker cp paglias_wordpress:/var/www/html/wp-config.php /root/wp-config.php

# 2. Modificalo sulla VPS con nano/vi
nano /root/wp-config.php

# 3. Rimettilo dentro il container
docker cp /root/wp-config.php paglias_wordpress:/var/www/html/wp-config.php

# 4. Risistema il proprietario (docker cp lo rimette come root, va riallineato a www-data)
docker exec paglias_wordpress chown www-data:www-data /var/www/html/wp-config.php
```
Nessun riavvio del container necessario: Apache/PHP rileggono il file a ogni richiesta.

### Verifica siteurl/home nel database (se serve un controllo manuale)

Il client `mysql` non è presente nell'immagine `mariadb:11` — usare `mariadb` al suo posto:
```bash
docker exec -it paglias_db mariadb -u wpuser -p wordpress -e \
  "UPDATE wp_options SET option_value='https://paglias.org' WHERE option_name IN ('siteurl','home');"
```
Nota: il database di WordPress (`paglias_db`) è isolato sulla rete `internal` dedicata dello stack — non è raggiungibile da Adminer (che vive nello stack `webfeste`, su un'altra rete). Per interventi sul DB di WordPress, passare sempre da riga di comando come sopra, non da Adminer.

## Backup del database

Ogni notte un backup automatico salva i database (e i file di WordPress) e il server di casa lo conserva con la storia: vedi [backup-casa.md](./backup-casa.md). I comandi qui sotto servono per un dump al volo.

Il database WordPress (volume Docker named `db_data` dello stack `wordpress-site`) è incluso nel backup Akeeba se il plugin è configurato per il dump integrato (comportamento di default per i backup completi).

Per un backup del DB *indipendente* da Akeeba:
```bash
docker exec paglias_db mariadb-dump -u wpuser -p wordpress > backup-db-$(date +%F).sql
```

Lo stesso vale per il database di `webfeste` (`webfeste_db`):
```bash
docker exec webfeste_db mariadb-dump -u webfeste -p webfeste > backup-webfeste-db-$(date +%F).sql
```

## Storico della migrazione (WordPress bind mount)

- Volume originale: `paglias-website_wp_data` (volume Docker named, creato dallo stack `paglias-website`)
- Convertito in bind mount `/opt/paglias-site/wordpress` per permettere accesso SFTP comodo
- Procedura di copia usata (container temporaneo Alpine):
  ```bash
  docker run --rm \
    -v paglias-website_wp_data:/source \
    -v /opt/paglias-site/wordpress:/dest \
    alpine sh -c "cp -av /source/. /dest/"
  ```
- Il volume Docker originale `paglias-website_wp_data` è stato mantenuto come rete di sicurezza dopo la migrazione, da rimuovere solo dopo aver verificato la stabilità del nuovo setup
- Attenzione: durante la migrazione è stato creato per errore un volume vuoto chiamato semplicemente `wp_data` (senza prefisso progetto) — da non confondere con quello reale, da rimuovere quando non più necessario con `docker volume rm wp_data`

## Diagnostica Traefik/certificati — comandi utili

Utili durante troubleshooting di routing, certificati o container che non rispondono (vedi anche [networking.md](./networking.md)):

```bash
# Stato e log dei container coinvolti
docker ps -a | grep paglias
docker logs paglias_wordpress --tail 50
docker logs traefik --since 5m

# Verifica reti a cui è collegato un container (utile per capire problemi di raggiungibilità)
docker inspect paglias_wordpress | grep -A 10 Networks

# Test diretto in locale sulla VPS, bypassando DNS
curl -v -H "Host: <dominio>" http://localhost/
curl -v -k -H "Host: <dominio>" https://localhost/
```

# Aggiornamenti — come controllare e applicare

Lo stack del sito ha tre livelli da tenere aggiornati, dal più al meno urgente:

| Livello | Cosa | Dove si aggiorna |
|---|---|---|
| WordPress | nucleo, plugin, temi | Bacheca → Aggiornamenti |
| Immagini Docker | `wordpress:php8.3-apache` (PHP, Apache), `mariadb:11`, `traefik:v2.11` | Portainer |
| Sistema operativo | pacchetti Ubuntu, kernel | `apt` sulla VPS |

I comandi qui sotto si lanciano da **PowerShell di Windows** e usano l'alias `vps` con la chiave in 1Password (vedi [networking.md](./networking.md#accesso-ssh)). Dalla `ssh` di Git Bash non funzionano, perché non vede l'agente di 1Password.

## 1. WordPress: plugin, temi, nucleo

### Controllare

```powershell
ssh vps "docker run --rm --network container:paglias_wordpress --volumes-from paglias_wordpress --user 33:33 wordpress:cli php -d memory_limit=512M /usr/local/bin/wp plugin list --update=available"
```

```powershell
ssh vps "docker run --rm --network container:paglias_wordpress --volumes-from paglias_wordpress --user 33:33 wordpress:cli php -d memory_limit=512M /usr/local/bin/wp theme list --update=available"
```

```powershell
ssh vps "docker run --rm --network container:paglias_wordpress --volumes-from paglias_wordpress --user 33:33 wordpress:cli php -d memory_limit=512M /usr/local/bin/wp core check-update"
```

Come funziona: un container usa-e-getta con WP-CLI che condivide file e rete del container `paglias_wordpress`, quindi vede lo stesso sito e lo stesso database, e alla fine si cancella.

- `memory_limit=512M` è necessario: con i 128 MB di default WP-CLI esaurisce la memoria caricando il tema Astra.
- I `PHP Warning` di `AkeebaBackupWPUpdater.php` si ignorano: il controllo aggiornamenti di Akeeba non riceve risposta dal suo server quando gira da riga di comando.
- Lo stesso elenco si vede anche in Bacheca → Aggiornamenti.

### Aggiornare

Dalla bacheca, in quest'ordine:

1. **Backup Akeeba** prima di tutto (e scaricarlo: [backup-restore.md](./backup-restore.md#scaricare-un-backup-sul-pc)).
2. **WooCommerce da solo**, poi controllare negozio e checkout. Se chiede l'aggiornamento del database, confermare.
3. Gli altri plugin. **Elementor** ed **Essential Addons for Elementor** insieme, perché dipendono l'uno dall'altro.
4. Il tema **Astra**. Le personalizzazioni stanno nel tema child `astra-child`, che non viene toccato.
5. **MailPoet Premium** va tenuto alla stessa versione di **MailPoet**. Il suo aggiornamento arriva solo con la licenza attiva.

## 2. Immagini Docker

### Controllare

Le immagini hanno tag "mobili" (`php8.3-apache`, `11`, `v2.11`): lo stesso tag viene ripubblicato con le patch di sicurezza. Per vedere quanto sono vecchie quelle in uso:

```powershell
ssh vps "docker ps --format '{{.Names}}  {{.Image}}  {{.RunningFor}}'"
```

```powershell
ssh vps "docker image ls --format '{{.Repository}}:{{.Tag}}  {{.CreatedSince}}'"
```

Se un'immagine ha più di un mese, è quasi certo che ne esista una più nuova con lo stesso tag.

### Aggiornare

Lo stack è deployato da **Portainer** col metodo "Repository". In Portainer: Stacks → stack del sito → **Pull and redeploy**, con l'opzione **Re-pull image** attiva. Senza quell'opzione Portainer ricrea i container con le immagini già presenti.

Prima fare un backup Akeeba: l'aggiornamento di MariaDB tocca il database.

Traefik è sul ramo **v2.11**: il passaggio a **v3** non è un semplice aggiornamento, perché alcune etichette e opzioni cambiano. Va pianificato come lavoro a parte.

## 3. Sistema operativo Ubuntu

### Controllare

```powershell
ssh vps "apt list --upgradable; ls /var/run/reboot-required"
```

Se esiste `/var/run/reboot-required`, un aggiornamento già installato (di solito il kernel) aspetta un riavvio.

### Aggiornare

```powershell
ssh vps "apt update && apt upgrade -y"
```

Il riavvio (`ssh vps reboot`) spegne per un paio di minuti **tutti** i siti della VPS, non solo paglias.org: farlo in un momento tranquillo. I container ripartono da soli (`restart: unless-stopped`).

## Ultimo controllo

**2026-12-05**: WordPress 7.1.5 aggiornato; 9 plugin e il tema Astra da aggiornare (aggiornamento in corso dalla bacheca). Immagini Docker di settembre, con versioni più nuove disponibili. 5 pacchetti Ubuntu da aggiornare e riavvio in sospeso.

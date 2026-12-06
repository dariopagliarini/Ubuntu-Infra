# Log delle decisioni

Formato: data — titolo, poi Perché / Come / Note.

---

## 2026 — Isolamento di Traefik in uno stack dedicato

**Perché**: separare il reverse proxy dagli stack applicativi (inizialmente Traefik viveva dentro lo stack `webfeste`), per poterlo riusare come reverse proxy condiviso anche per nuovi stack (es. `paglias-website`) senza accoppiarli tra loro.

**Come**: creata una rete Docker esterna condivisa chiamata `proxy`; Traefik spostato in uno stack separato che la referenzia; gli altri stack (es. `paglias-website`) si collegano alla stessa rete `proxy` per essere raggiungibili da Traefik, mantenendo una rete `internal` separata per la comunicazione privata (es. WordPress ↔ DB).

**Note**: lo stack `webfeste` mantiene comunque la propria rete storica `webfeste_default` per i suoi servizi interni (adminer, api, db, php, seq).

---

## 2026 — Migrazione del sito da TopHost a container Docker su Ionos

**Perché**: consolidare hosting web sulla VPS Ionos già in uso per altri servizi, evitare di pagare hosting su più provider.

**Come**: nuovo stack Docker `paglias-website` (WordPress + MariaDB) su Ionos, backup del sito precedente fatto con Akeeba Backup for WordPress prima della migrazione, dominio e DNS spostati da TopHost a Ionos, Traefik configurato per servire `paglias.org` (con redirect HTTP→HTTPS e www→apex).

**Note**: piano hosting TopHost da dismettere dopo verifica — vedi [domini-hosting.md](./domini-hosting.md).

---

## 2026-09-14 — Bind mount invece di volume named per WordPress

**Perché**: serve un accesso comodo via WinSCP/SFTP per scaricare e ricaricare i backup generati da Akeeba Backup; un volume Docker named non è facilmente navigabile da fuori (i file finiscono sotto `/var/lib/docker/volumes/...`, accessibile solo con permessi elevati e path poco pratico).

**Come**:
- Copiati i dati dal volume named `paglias-website_wp_data` alla cartella `/opt/paglias-site/wordpress` tramite un container Alpine temporaneo (`docker run --rm -v paglias-website_wp_data:/source -v /opt/paglias-site/wordpress:/dest alpine cp -av /source/. /dest/`)
- Aggiornato il `docker-compose.yml` dello stack `paglias-website`: il servizio `wordpress` monta ora `/opt/paglias-site/wordpress:/var/www/html` invece del volume named
- Permessi impostati a `33:33` (www-data) sulla cartella
- Container ricreato con `docker compose up -d --force-recreate wordpress`

**Note**:
- Il volume Docker originale `paglias-website_wp_data` mantenuto temporaneamente come rete di sicurezza, da rimuovere solo dopo verifica di stabilità
- Durante il processo creato per errore un volume vuoto chiamato `wp_data` (senza prefisso progetto) — non contiene dati, da rimuovere quando comodo
- Il volume del database (`paglias-website_db_data`) è rimasto named, non necessita di accesso diretto via SFTP
- Dettagli completi della procedura in [backup-restore.md](./backup-restore.md)

---

## 2026-12-05 — Download dei backup Akeeba: percorso corretto e chiave per WinSCP

**Perché**: la documentazione indicava i backup in `wp-content/uploads/akeebabackupwp/backup/`, cartella che non esiste; e WinSCP non riusciva ad autenticarsi perché la chiave autorizzata sulla VPS sta nell'agente SSH di 1Password, che WinSCP non sa usare.

**Come**:
- Verificato via SSH che Akeeba salva in `/opt/paglias-site/wordpress/wp-content/backups/`
- Metodo consigliato: `scp vps:...` da PowerShell, che usa la chiave tramite 1Password
- Per WinSCP: chiave "Dario IONOS" esportata da 1Password con passphrase, ricifrata con `ssh-keygen -p` (il cifrario usato da 1Password dà "unrecognised cipher name" in WinSCP), convertita in `.ppk`. Accesso WinSCP verificato; la password che chiede a ogni connessione è la passphrase scelta nell'esportazione da 1Password

**Note**: `~/.ssh/id_ed25519` del PC non è autorizzata sulla VPS.

---

## 2026-12-05 — Email del sito inviate tramite MailPoet

**Perché**: controllando il negozio prima della vendita dei biglietti del cesto natalizio è emerso che il container `wordpress:php8.3-apache` non ha `sendmail`: le email di WooCommerce (conferme d'ordine, coordinate del bonifico) fallivano in silenzio. Su TopHost l'hosting forniva l'invio di posta, nel container no. In più i record DNS di autenticazione di MailPoet erano andati persi nel trasferimento del DNS da TopHost a Ionos.

**Come**:
- MailPoet → Impostazioni → Avanzate: attivato l'invio di tutte le email del sito tramite MailPoet (prima lo usava solo per le newsletter)
- Ricreati nel DNS Ionos `mailpoet1._domainkey`, `mailpoet2._domainkey` (CNAME) e `_mailpoet` (TXT), con i valori che MailPoet conservava; dominio riverificato con esito ok

**Note**: alternativa scartata: plugin SMTP con Gmail.

---

## 2026-12-05 — Ordini della lotteria completati subito, IBAN nell'email di conferma

**Perché**: i numeri della lotteria si vendono sulla fiducia: il numero è del cliente appena ordina, il bonifico arriva dopo. Il tema child completava gli ordini sull'hook `woocommerce_thankyou`, quindi:
- l'ordine nasceva "in sospeso" e partiva l'email "in sospeso finché non confermiamo il pagamento", falsa per questo negozio;
- il completamento scattava solo se il cliente vedeva la pagina di ringraziamento;
- le coordinate bancarie non arrivavano in nessuna email, perché WooCommerce le mette solo negli ordini in sospeso e l'email partiva quando l'ordine era già completato.

**Come**: nuovo `functions.php` del tema child, versionato in `paglias-website/astra-child/functions.php`:
- i filtri `woocommerce_bacs_process_payment_order_status` e `woocommerce_cod_process_payment_order_status` creano l'ordine già "completato" al checkout: il cliente riceve una sola email, "ordine completato";
- la funzione `paglias_bacs_details_in_email` aggiunge intestatario, banca, IBAN, BIC e causale "Ordine n. …" nell'email al cliente quando paga con bonifico.

Descrizione del bonifico al checkout riscritta in WooCommerce → Pagamenti. Verificato con l'ordine di prova #5084: una sola email al cliente con le coordinate, più l'avviso "Nuovo ordine" all'amministratore.

**Note**: come per `apache-mpm.conf`, il file sull'host va aggiornato a mano dopo ogni modifica nel repository (WinSCP → `/opt/paglias-site/wordpress/wp-content/themes/astra-child/`). Il file precedente è rimasto sul server come `functions.php.bak`. Il tema child non viene toccato dagli aggiornamenti di Astra.

---

## 2026-12-05 — Tabellone della lotteria generato dagli ordini

**Perché**: il tabellone (numeri 1-90 con il cognome di chi li ha presi) era tenuto a mano in un Excel (`Dropbox\Privato\Arvedi\Lotto\LottoAAAA_MM.xlsx`), esportato in PDF e caricato nella pagina pubblica "Tabellone" con lo shortcode `pdfjs-viewer`. Gli ordini WooCommerce contengono gli stessi dati: ricostruendo Pasqua 2026 dagli ordini coincidono 88 numeri su 90 (gli altri due erano venduti a mano).

**Come**: plugin `paglias-tabellone`, versionato in `paglias-website/paglias-tabellone/`, caricato a mano in `wp-content/plugins/`:
- shortcode `[paglias_tabellone]` (o `nomi="no"`) per la pagina pubblica, aggiornato a ogni ordine;
- pagina WooCommerce → Tabellone: titolo, premio, ruota, data, data di inizio vendita (gli ordini precedenti restano fuori), numero estratto in giallo, pulsante di stampa in A4 orizzontale, riepilogo "Soldi" per persona.

**Note**: i numeri venduti fuori dal sito vanno registrati come ordine manuale (WooCommerce → Ordini → Aggiungi ordine), così il sito resta l'unica fonte. Il plugin non sa chi ha pagato: per ora mostra solo quanto deve ciascuno. MailPoet era già configurato e pagato. Dettagli e valori dei record in [domini-hosting.md](./domini-hosting.md#record-per-linvio-email-di-wordpress-mailpoet). Procedura in [backup-restore.md](./backup-restore.md#scaricare-un-backup-sul-pc).

---

## 2026-09 — Isolamento di Traefik in uno stack dedicato + rete 'proxy' (attuazione)

**Perché**: Traefik viveva dentro lo stack `webfeste`, accoppiando il ciclo di vita del reverse proxy a quello degli altri servizi applicativi. Un redeploy di `webfeste` per un bug in api/db rischiava di riavviare anche Traefik e portare giù tutti i siti serviti.

**Come**:
- Creata una rete Docker esterna `proxy` (`docker network create proxy`), in sostituzione della rete `webfeste_default` generata automaticamente dallo stack.
- Traefik spostato in un nuovo stack dedicato `traefik`, deployato da Portainer via repository Git (non build, solo immagine pubblica `traefik:v2.11`).
- Riutilizzato il volume esistente dei certificati (`webfeste_letsencrypt` → montato nel nuovo stack come `letsencrypt`, con `external: true` e `name:` esplicito), per non perdere i certificati Let's Encrypt già emessi.
- Stack `webfeste` aggiornato: rimosso il servizio `traefik`, tutti gli altri servizi migrati sulla rete `proxy`.
- Il vecchio container `traefik` rimasto dentro webfeste dopo il primo redeploy è stato rimosso manualmente (Portainer non elimina da solo i servizi tolti dal compose, salvo l'opzione "prune").

**Note**: il certresolver di Traefik si chiama `le` (non `letsencrypt`) — dettaglio recuperato dal file compose reale, non andava indovinato.

---

## 2026-09 — Repository Ubuntu-Infra per infrastruttura pura

**Perché**: serve un unico posto per ricostruire l'intera infrastruttura da zero (Traefik, rete, WordPress) senza doverla tenere a memoria, distinto dal codice applicativo di WebFeste.

**Come**: creato un nuovo repository GitHub `Ubuntu-Infra` (locale in `S:\Progetti\Privato\Ubuntu-Infra`), con struttura:
```
Ubuntu-Infra/
├── .gitignore
├── traefik/
│   └── docker-compose.yml
└── wordpress-site/  (o paglias.org/)
    ├── docker-compose.yml
    └── .env.example
```
Gli stack `traefik` e `wordpress-site` sono deployati in Portainer col metodo "Repository", puntando a questo repo (branch `main`, path del compose specifico per ogni stack). Lo stack `webfeste` resta invece legato al repo `WebFeste` (contiene build context per api/php, non ha senso spostarlo qui).

**Note**: `.env` reali (password) NON versionati, esclusi via `.gitignore` (`.env`, `*.env`, `acme.json`, ecc., con eccezione per `*.env.example`). Per lo stack wordpress-site le variabili d'ambiente sono passate tramite il pannello "Environment variables" di Portainer in fase di deploy da Repository, senza bisogno di un file `.env` fisico sulla VPS.

---

## 2026-09 — Migrazione sito paglias.org da TopHost a container Docker (WordPress)

**Perché**: consolidare hosting su Ionos, eliminando il piano `topwebultra` su TopHost ed evitando un canone di hosting separato, visto che la VPS è già in uso per altri container.

**Come**:
- Nuovo stack `wordpress-site` (o `paglias`): WordPress (`wordpress:php8.3-apache`) + MariaDB (`mariadb:11`), database isolato su rete `internal` dedicata, WordPress su doppia rete (`proxy` + `internal`) con label `traefik.docker.network=proxy` esplicita — necessaria perché, senza questa label, Traefik tentava di raggiungere il container sull'IP della rete interna invece che su quella condivisa, causando un errore 504 Gateway Timeout.
- Test effettuato prima su un secondo hostname DDNS dedicato (`paglias-test.xubi.org` su Dynu), per evitare conflitti di routing con `festewebapp.ddnsfree.com` (già usato da `webfeste_php` con la stessa regola Host, senza distinzione di path — le due regole erano in conflitto e Traefik instradava in modo non prevedibile).
- Ripristino contenuti tramite il backup Akeeba Backup for WordPress già esistente: upload di `kickstart.php` + archivio `.jpa` nella webroot del container (via SCP sulla VPS, poi `docker cp` dentro il container), esecuzione di Kickstart/ANGIE da browser, che gestisce anche l'aggiornamento del dominio nel database durante il ripristino.
- Al termine dei test, switch DNS di `paglias.org` (record A) da TopHost verso l'IP della VPS, e aggiornamento delle label Traefik da `paglias-test.xubi.org` a `paglias.org`.

**Note**:
- Dopo ogni ripristino Akeeba va riapplicata a mano la modifica a `wp-config.php` per far sì che WordPress si fidi dell'header `X-Forwarded-Proto` inviato da Traefik, altrimenti si genera un loop di redirect infinito (`ERR_TOO_MANY_REDIRECTS`) dietro il reverse proxy. Snippet da aggiungere prima di `/* That's all, stop editing! */`:
  ```php
  if (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https') {
      $_SERVER['HTTPS'] = 'on';
  }
  ```
  Procedura per applicarla (il container non ha editor testuali): estrarre con `docker cp paglias_wordpress:/var/www/html/wp-config.php ./wp-config.php`, modificare sull'host, rimettere dentro con `docker cp`, poi risistemare il proprietario con `docker exec paglias_wordpress chown www-data:www-data /var/www/html/wp-config.php` (`docker cp` rimette il file come `root`, diverso dal resto dei file `www-data`).
- `kickstart.php` e l'archivio `.jpa` vanno sempre rimossi dalla webroot subito dopo il ripristino, per non lasciarli accessibili pubblicamente.

---

## 2026-09 — Trasferimento dominio paglias.org da TopHost a Ionos

**Perché**: completare il consolidamento — un solo pannello per dominio, hosting e VPS, coerente con l'obiettivo iniziale di non pagare/gestire su più provider.

**Come**: richiesto codice EPP su TopHost e sbloccato il dominio, poi avviato il trasferimento dal pannello Ionos scegliendo l'opzione "nameserver Ionos" invece di "mantieni impostazioni attuali", per svincolare completamente la gestione DNS da TopHost (necessario perché la zona DNS di TopHost sarebbe comunque sparita alla chiusura dell'account). Dopo il completamento del trasferimento, ricreato manualmente su Ionos il record A (verso l'IP della VPS) e **cancellato il record AAAA di default di Ionos**.

**Note**: la VPS non ha un indirizzo IPv6 pubblico globale (solo un indirizzo link-local `fe80::...` sull'interfaccia `ens6`) — un record AAAA presente (sia su TopHost inizialmente, sia quello di default creato da Ionos dopo il trasferimento) puntava a un indirizzo non funzionante, causando un fallimento di validazione ACME/Let's Encrypt (`403 unauthorized`, risposta 404 sulla challenge HTTP). Diagnosticato tramite `docker logs traefik` e risolto entrambe le volte cancellando il record AAAA. I record MX/SPF/DKIM/DomainConnect creati di default da Ionos nella zona DNS sono innocui e non collegati a nessun servizio attivato — lasciati come sono, non generano costi né conflitti.

---

## 2026-09 — Decisione: nessun servizio email sul dominio

**Perché**: le 5 caselle email su TopHost (configurate a suo tempo per sé e la famiglia) risultavano completamente inutilizzate da nessuno.

**Come**: nessuna migrazione email effettuata. Nessun inoltro, nessuna casella attivata su Ionos/Zoho/altro. La posta sparisce insieme alla chiusura di TopHost, senza alcuna sostituzione.

**Note**: se in futuro servisse un indirizzo email sporadico su questo dominio, l'opzione più semplice e gratuita resta un inoltro (es. Cloudflare Email Routing) verso la casella Gmail personale già in uso, con "Invia posta come" lato Gmail per poter anche scrivere "da" quell'indirizzo — da valutare solo se e quando servirà davvero, non preventivamente.

---

## 2026-09 — Hardening dello stack webfeste

**Perché**: revisione di sicurezza e resilienza del compose esistente, emersa durante il lavoro di separazione di Traefik.

**Come**:
- Rimossa l'esposizione pubblica diretta delle porte di `mariadb` (`3306:3306`) e `seq` (`5341:80`): entrambi raggiungibili solo tramite rete Docker interna o tramite Traefik (Seq instradato su `/logs`, con middleware `stripprefix` per rimuovere il prefisso prima di passare la richiesta al container).
- Creata rete `internal` dedicata (nome esplicito `webfeste_internal`, per non dipendere dal nome dello stack in Portainer) per isolare `mariadb`, non più raggiungibile dalla rete condivisa `proxy`; `api`, `adminer`, `phpapp` collegati sia a `proxy` che a `internal`, con label `traefik.docker.network=proxy` per evitare ambiguità di routing (stesso problema incontrato e risolto per WordPress).
- Middleware `redirect` ridefinito in modo identico sulle label di ogni servizio che lo usa (non solo su `api` come in origine), per non dipendere dalla disponibilità di un singolo container — un riavvio/crash di `api` aveva già causato la sparizione temporanea del redirect per tutti gli altri router.
- Aggiunto healthcheck a `mariadb` (`healthcheck.sh --connect --innodb_initialized`); `api`/`phpapp` ora attendono `condition: service_healthy` su mariadb invece di `service_started`, per evitare tentativi di connessione prematuri.
- Tag immagine fissati a versione major esplicita invece di `latest`: `mariadb:11`, `datalust/seq:2025.2` — evita che un futuro `docker pull`/redeploy sposti inavvertitamente a una major version successiva con formato dati incompatibile.

**Note**: se in futuro serve accedere al database da uno strumento esterno (es. MySQL Workbench), preferire un tunnel SSH temporaneo invece di riesporre la porta 3306 pubblicamente.

---

## 2026-09-19 — Tappo ai processi di Apache di WordPress

**Perche'**: la VPS ha 1,8 GB e nessuno swap. Con tutti gli stack accesi restavano 441 MB disponibili. L'immagine `wordpress:php8.3-apache` usa mpm_prefork con `MaxRequestWorkers 150`: poche visite contemporanee bastano a esaurire la memoria, e il kernel uccide un container a sua scelta — potenzialmente il database delle feste durante una serata.

**Come**: file `apache-mpm.conf`, versionato in `paglias-website/` e copiato sull'host in `/opt/paglias-site/apache-mpm.conf`, montato in sola lettura su `/etc/apache2/conf-enabled/zzz-mpm.conf`. Il prefisso `zzz-` serve perche' Apache legge quella cartella in ordine alfabetico e vince l'ultimo file. Valori: `MaxRequestWorkers 8`, `MaxSpareServers 5`, `MaxConnectionsPerChild 500`.

**Misure del 19/09/2026, senza il tappo**: WordPress occupava 378 MB con una decina di processi; il costo reale di un processo e' 25-48 MB (PSS). RSS diceva 130-155 MB per processo, ma conta piu' volte la memoria condivisa: la somma degli RSS superava i 900 MB contro 379 MB di PSS totali. Il PSS si legge dall'host (`docker top` piu' `/proc/<pid>/smaps_rollup`): dentro il container manca la capability SYS_PTRACE e la lettura viene negata.

**Note**:
- A 8 processi WordPress sta intorno ai 280 MB, 360 nel caso peggiore. Se il sito rallenta con piu' visite contemporanee si sale a 12 e si rimisura.
- Il file sull'host va aggiornato a mano dopo ogni modifica nel repository: il bind mount punta a `/opt`, non alla copia che Portainer clona.
- Da fare insieme: swap da 2 GB con `vm.swappiness=10`, che la VPS non ha. Senza, il kernel non ha alternative all'uccidere un container.
- Seq (122 MB) sparisce con il passaggio da WebFeste a Feste.Online; i due MariaDB (140 e 95 MB) restano separati: unirli varrebbe meno e legherebbe il sito alle feste.

---

## 2026-12-06 — Backup notturno della VPS, con la storia sul server di casa

**Perché**: lo script `backup-server.sh` (settembre) esisteva sulla VPS ma non era mai stato pianificato (un solo backup, del 2026-09-25), non includeva i file di WordPress e teneva tutto sulla VPS stessa: con la VPS persa o violata, si perdevano anche i backup.

**Come**:
- VPS: `backup-server.sh` ora archivia anche `/opt/paglias-site/wordpress` (senza `tmp` e i backup Akeeba, che pesano GB), tiene 7 giorni, usa `gzip --rsyncable` e scrive `.completato` se tutto riesce. Lo lancia ogni notte `backup-server.timer` (02:30 UTC).
- Casa: container LXC 105 `backup` sul Proxmox (Debian 12, non privilegiato), con l'SSD Samsung 860 EVO 1 TB via USB montato sul Proxmox in `/mnt/dati` (etichetta `dati`, `nofail`). Alle 06:00 `backup-vps.sh` scarica `/opt/backups` con rsync e lo salva con restic: 7 giornaliere, 4 settimanali, 12 mensili.
- Accesso: utente `homebackup` sulla VPS, con la chiave forzata a `rrsync -ro /opt/backups/`. Scarica casa, la VPS non ha chiavi per entrare a casa.
- Script e procedura nel repository: `backup/` e [backup-casa.md](./backup-casa.md). Prima esistevano solo sulla VPS.

**Note**: la password dell'archivio restic sta anche in 1Password. Avvisi su healthchecks.io per i tre script (aggiunti lo stesso giorno: [backup-casa.md](./backup-casa.md#avvisi-con-healthchecksio)). Manca ancora una copia fuori casa. L'SSD conteneva una vecchia partizione NTFS "Ripristino", non più necessaria, cancellata dalla formattazione. Lo stesso SSD tiene le fotografie personali (non sul PC, che è del lavoro), con una seconda copia restic sul disco Toshiba fatta dal Proxmox ogni giorno: vedi [backup-casa.md](./backup-casa.md#fotografie).

---

## Template per nuove voci

```markdown
## AAAA-MM-GG — Titolo della decisione

**Perché**: ...

**Come**: ...

**Note**: ...
```

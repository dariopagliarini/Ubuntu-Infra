<?php
/**
 * Plugin Name: Paglias Tabellone
 * Description: Tabellone della lotteria (numeri 1-90) costruito in tempo reale dagli ordini WooCommerce. Shortcode [paglias_tabellone] per la pagina pubblica, pagina WooCommerce → Tabellone per impostazioni, stampa in PDF e riepilogo dei soldi.
 * Version: 1.4.0
 * Author: Dario Pagliarini
 * Requires Plugins: woocommerce
 * Text Domain: paglias-tabellone
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const PAGLIAS_TAB_OPTION = 'paglias_tabellone';
const PAGLIAS_TAB_STATI  = array( 'wc-completed', 'wc-processing', 'wc-on-hold' );

// Meta dell'ordine con data e ora in cui e' stato segnato come pagato (vuoto = da pagare).
const PAGLIAS_TAB_META_PAGATO = '_paglias_pagato';

/**
 * Impostazioni della lotteria in corso, con i valori di partenza.
 */
function paglias_tab_impostazioni() {
	$default = array(
		'gruppo'          => 'Gruppo "Fabio Moreni"',
		'titolo'          => 'S.Natale 2026',
		'premio'          => 'Cesto Natalizio',
		'ruota'           => 'BARI',
		'data_estrazione' => "GIOVEDI' 17/12/2026",
		'inizio_vendita'  => '2026-12-01',
		'estratto'        => '',
	);
	return wp_parse_args( (array) get_option( PAGLIAS_TAB_OPTION, array() ), $default );
}

/**
 * Numero della lotteria (1-90) di una riga d'ordine: il prodotto si chiama "#NN".
 */
function paglias_tab_numero( $item ) {
	if ( preg_match( '/(\d{1,2})/', $item->get_name(), $m ) ) {
		$n = (int) $m[1];
		return ( $n >= 1 && $n <= 90 ) ? $n : 0;
	}
	return 0;
}

function paglias_tab_maiuscole( $testo ) {
	return mb_convert_case( mb_strtolower( trim( (string) $testo ) ), MB_CASE_TITLE, 'UTF-8' );
}

/**
 * Raccoglie dagli ordini della vendita in corso chi ha preso quale numero.
 *
 * @return array{numeri: array, persone: array}
 */
function paglias_tab_dati( $inizio_vendita ) {
	$chiave = 'paglias_tab_' . md5( '1.1.0|' . $inizio_vendita . '|' . get_option( 'paglias_tab_versione', 1 ) );
	$dati   = get_transient( $chiave );
	if ( is_array( $dati ) ) {
		return $dati;
	}

	$ordini = wc_get_orders(
		array(
			'limit'        => -1,
			'status'       => PAGLIAS_TAB_STATI,
			'date_created' => '>=' . $inizio_vendita,
			'orderby'      => 'date',
			'order'        => 'ASC',
		)
	);

	$numeri  = array();
	$persone = array();
	foreach ( $ordini as $ordine ) {
		$cognome = paglias_tab_maiuscole( $ordine->get_billing_last_name() );
		$nome    = paglias_tab_maiuscole( $ordine->get_billing_first_name() );
		if ( '' === $cognome ) {
			$cognome = $nome;
			$nome    = '';
		}
		$email = strtolower( trim( $ordine->get_billing_email() ) );
		$chi   = '' !== $email ? $email : 'ordine-' . $ordine->get_id();

		$presi = array();
		foreach ( $ordine->get_items() as $riga ) {
			$n = paglias_tab_numero( $riga );
			if ( $n ) {
				// In caso di doppioni vince l'ordine piu' recente.
				$numeri[ $n ] = array(
					'cognome' => $cognome,
					'nome'    => $nome,
					'chi'     => $chi,
				);
				$presi[]      = $n;
			}
		}
		if ( ! $presi ) {
			continue;
		}

		if ( ! isset( $persone[ $chi ] ) ) {
			$persone[ $chi ] = array(
				'nome'    => trim( $cognome . ' ' . $nome ),
				'email'   => $email,
				'numeri'  => array(),
				'valore'  => 0.0, // prezzo pieno dei numeri
				'totale'  => 0.0, // quanto deve davvero, sconti inclusi
				'pagato'  => 0.0,
				'metodi'  => array(),
				'ordini'  => array(),
			);
		}
		$totale  = (float) $ordine->get_total();
		$pagato  = (string) $ordine->get_meta( PAGLIAS_TAB_META_PAGATO );
		sort( $presi );
		$persone[ $chi ]['numeri']   = array_merge( $persone[ $chi ]['numeri'], $presi );
		$persone[ $chi ]['valore']  += (float) $ordine->get_subtotal();
		$persone[ $chi ]['totale']  += $totale;
		$persone[ $chi ]['pagato']  += '' !== $pagato ? $totale : 0.0;
		$persone[ $chi ]['metodi'][] = $ordine->get_payment_method_title();
		$persone[ $chi ]['ordini'][] = array(
			'id'     => $ordine->get_id(),
			'numeri' => $presi,
			'totale' => $totale,
			'pagato' => $pagato,
		);
	}

	// Etichetta sotto il numero: il cognome, con l'iniziale del nome quando
	// due persone diverse hanno lo stesso cognome ("Cavalli N.").
	$per_cognome = array();
	foreach ( $numeri as $info ) {
		$per_cognome[ mb_strtolower( $info['cognome'] ) ][ $info['chi'] ] = true;
	}
	foreach ( $numeri as $n => $info ) {
		$omonimi              = count( $per_cognome[ mb_strtolower( $info['cognome'] ) ] ) > 1;
		$numeri[ $n ]['etichetta'] = ( $omonimi && '' !== $info['nome'] )
			? $info['cognome'] . ' ' . mb_substr( $info['nome'], 0, 1 ) . '.'
			: $info['cognome'];
	}

	foreach ( $persone as &$p ) {
		sort( $p['numeri'] );
		$p['metodi'] = array_values( array_unique( array_filter( $p['metodi'] ) ) );
	}
	unset( $p );
	uasort(
		$persone,
		function ( $a, $b ) {
			return strcasecmp( $a['nome'], $b['nome'] );
		}
	);

	$dati = array(
		'numeri'  => $numeri,
		'persone' => $persone,
	);
	set_transient( $chiave, $dati, HOUR_IN_SECONDS );
	return $dati;
}

/**
 * Ogni cambiamento di un ordine invalida la cache del tabellone.
 */
function paglias_tab_svuota_cache() {
	update_option( 'paglias_tab_versione', microtime( true ), false );
}
foreach ( array( 'woocommerce_new_order', 'woocommerce_update_order', 'woocommerce_order_status_changed', 'woocommerce_trash_order', 'woocommerce_untrash_order', 'woocommerce_delete_order', 'wp_trash_post', 'untrashed_post', 'before_delete_post' ) as $paglias_tab_hook ) {
	add_action( $paglias_tab_hook, 'paglias_tab_svuota_cache' );
}

function paglias_tab_css() {
	return '
.ptab{font-family:"Segoe UI",system-ui,-apple-system,Roboto,"Helvetica Neue",Arial,sans-serif;color:#000;background:#fff;max-width:1100px;margin:0 auto;padding:16px;box-sizing:border-box}
.ptab-scroll{overflow-x:auto}
.ptab-testa{display:grid;grid-template-columns:1fr 2fr 1fr;align-items:start;margin-bottom:12px}
.ptab-premio{font-size:17px;font-weight:600;line-height:1.3}
.ptab-premio-nome{display:block;font-size:27px;font-weight:800;margin-top:2px}
.ptab-titolo{text-align:center;font-size:30px;font-weight:bold;line-height:1.25}
.ptab-conteggio{text-align:right;font-size:15px;color:#8c8c8c}
.ptab table{border-collapse:collapse;width:100%;min-width:640px;table-layout:fixed;border:2px solid #000}
.ptab td{border:1px solid #000;text-align:center;vertical-align:top;height:62px;padding:4px 2px;overflow:hidden}
.ptab .n{display:block;font-size:28px;font-weight:bold;line-height:1.1}
.ptab .nome{display:block;font-size:14px;font-weight:600;line-height:1.2;word-break:break-word}
.ptab td.estratto{background:#ff0}
.ptab-piede{text-align:center;font-size:21px;font-weight:600;margin-top:18px;line-height:1.9}
.ptab-evid{display:inline-block;font-size:28px;font-weight:800;background:#ffe600;border:2px solid #000;border-radius:6px;padding:0 12px;margin:0 6px;line-height:1.35;-webkit-print-color-adjust:exact;print-color-adjust:exact}
@media (max-width:700px){.ptab-titolo{font-size:20px}.ptab-premio{font-size:13px}.ptab-premio-nome{font-size:18px}.ptab-conteggio{font-size:12px}}
@media print{
@page{size:A4 landscape;margin:8mm}
.ptab{max-width:none;padding:0;break-inside:avoid;page-break-inside:avoid}
.ptab-testa{margin-bottom:3mm}
.ptab-titolo{font-size:22pt}
.ptab-conteggio{font-size:10pt}
.ptab-premio{font-size:12pt}
.ptab-premio-nome{font-size:19pt}
.ptab table{min-width:0}
.ptab td{height:14mm;padding:1mm 1px}
.ptab .n{font-size:20pt}
.ptab .nome{font-size:10pt}
.ptab td.estratto{-webkit-print-color-adjust:exact;print-color-adjust:exact}
.ptab-piede{margin-top:3mm;font-size:14pt;line-height:1.6}
.ptab-evid{font-size:19pt;padding:0 8px}
}
';
}

/**
 * Il tabellone in HTML, impaginato come il vecchio PDF.
 */
function paglias_tab_html( $mostra_nomi = true, $imp = null ) {
	$imp     = $imp ? $imp : paglias_tab_impostazioni();
	$dati    = paglias_tab_dati( $imp['inizio_vendita'] );
	$numeri  = $dati['numeri'];
	$estratto = (int) $imp['estratto'];

	ob_start();
	echo '<style>' . paglias_tab_css() . '</style>'; // phpcs:ignore WordPress.Security.EscapeOutput
	echo '<div class="ptab"><div class="ptab-testa">';
	echo '<div class="ptab-premio"><u>1° ed unico premio</u>:<span class="ptab-premio-nome">' . esc_html( $imp['premio'] ) . '</span></div>';
	echo '<div class="ptab-titolo">' . esc_html( $imp['gruppo'] ) . '<br>' . esc_html( $imp['titolo'] ) . '</div>';
	echo '<div class="ptab-conteggio">' . count( $numeri ) . '/90</div>';
	echo '</div><div class="ptab-scroll"><table>';
	for ( $riga = 0; $riga < 9; $riga++ ) {
		echo '<tr>';
		for ( $col = 1; $col <= 10; $col++ ) {
			$n      = $riga * 10 + $col;
			$classe = $n === $estratto ? ' class="estratto"' : '';
			$nome   = ( $mostra_nomi && isset( $numeri[ $n ] ) ) ? $numeri[ $n ]['etichetta'] : '';
			echo '<td' . $classe . '><span class="n">' . $n . '</span><span class="nome">' . esc_html( $nome ) . '</span></td>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</tr>';
	}
	echo '</table></div>';
	echo '<div class="ptab-piede">1° numero estratto sulla ruota di <span class="ptab-evid">' . esc_html( $imp['ruota'] ) . '</span> il giorno <span class="ptab-evid">' . esc_html( $imp['data_estrazione'] ) . '</span></div>';
	echo '</div>';
	return ob_get_clean();
}

/**
 * [paglias_tabellone] oppure [paglias_tabellone nomi="no"] per nascondere i nomi.
 */
add_shortcode(
	'paglias_tabellone',
	function ( $atts ) {
		$atts = shortcode_atts( array( 'nomi' => 'si' ), $atts, 'paglias_tabellone' );
		return paglias_tab_html( 'no' !== strtolower( $atts['nomi'] ) );
	}
);

/**
 * Pagina WooCommerce → Tabellone: impostazioni, stampa, riepilogo soldi.
 */
add_action(
	'admin_menu',
	function () {
		add_submenu_page( 'woocommerce', 'Tabellone', 'Tabellone', 'manage_woocommerce', 'paglias-tabellone', 'paglias_tab_pagina_admin' );
	},
	60
);

function paglias_tab_salva() {
	if ( ! isset( $_POST['paglias_tab_nonce'] ) || ! current_user_can( 'manage_woocommerce' ) ) {
		return false;
	}
	check_admin_referer( 'paglias_tab_salva', 'paglias_tab_nonce' );
	$imp = paglias_tab_impostazioni();
	foreach ( array_keys( $imp ) as $campo ) {
		if ( isset( $_POST[ $campo ] ) ) {
			$imp[ $campo ] = sanitize_text_field( wp_unslash( $_POST[ $campo ] ) );
		}
	}
	if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $imp['inizio_vendita'] ) ) {
		$imp['inizio_vendita'] = gmdate( 'Y-m-d' );
	}
	$imp['estratto'] = ( (int) $imp['estratto'] >= 1 && (int) $imp['estratto'] <= 90 ) ? (string) (int) $imp['estratto'] : '';
	update_option( PAGLIAS_TAB_OPTION, $imp, false );
	paglias_tab_svuota_cache();
	return true;
}

/**
 * Segna come pagati (o da pagare) uno o piu' ordini, dalla tabella Soldi.
 * Lascia una nota nell'ordine, cosi' resta la cronologia.
 */
function paglias_tab_segna_pagamento() {
	if ( ! isset( $_POST['paglias_tab_pagamento'] ) || ! current_user_can( 'manage_woocommerce' ) ) {
		return '';
	}
	check_admin_referer( 'paglias_tab_pagamento', 'paglias_tab_pagamento' );
	$pagato = ! empty( $_POST['pagato'] );
	$ids    = array_filter( array_map( 'absint', explode( ',', sanitize_text_field( wp_unslash( $_POST['ordini'] ?? '' ) ) ) ) );
	$fatti  = array();
	foreach ( $ids as $id ) {
		$ordine = wc_get_order( $id );
		if ( ! $ordine ) {
			continue;
		}
		$gia = '' !== (string) $ordine->get_meta( PAGLIAS_TAB_META_PAGATO );
		if ( $pagato && ! $gia ) {
			$ordine->update_meta_data( PAGLIAS_TAB_META_PAGATO, current_time( 'mysql' ) );
			$ordine->add_order_note( 'Pagamento ricevuto (segnato dal Tabellone).', false, true );
		} elseif ( ! $pagato && $gia ) {
			$ordine->delete_meta_data( PAGLIAS_TAB_META_PAGATO );
			$ordine->add_order_note( 'Pagamento tolto: di nuovo da pagare (dal Tabellone).', false, true );
		} else {
			continue;
		}
		$ordine->save();
		$fatti[] = '#' . $id;
	}
	paglias_tab_svuota_cache();
	if ( ! $fatti ) {
		return '';
	}
	return ( $pagato ? 'Segnati come pagati: ' : 'Tornati da pagare: ' ) . implode( ', ', $fatti ) . '.';
}

/**
 * Pulsante che segna pagati o da pagare gli ordini indicati.
 */
function paglias_tab_pulsante_pagamento( array $ids, $pagato, $testo, $classe = 'button button-small' ) {
	?>
	<form method="post" style="display:inline;margin:0">
		<?php wp_nonce_field( 'paglias_tab_pagamento', 'paglias_tab_pagamento' ); ?>
		<input type="hidden" name="ordini" value="<?php echo esc_attr( implode( ',', $ids ) ); ?>">
		<input type="hidden" name="pagato" value="<?php echo $pagato ? '1' : ''; ?>">
		<button type="submit" class="<?php echo esc_attr( $classe ); ?>"><?php echo esc_html( $testo ); ?></button>
	</form>
	<?php
}

function paglias_tab_pagina_admin() {
	$messaggio = paglias_tab_segna_pagamento();
	$salvato   = paglias_tab_salva();
	$imp     = paglias_tab_impostazioni();
	$dati    = paglias_tab_dati( $imp['inizio_vendita'] );
	$campi   = array(
		'gruppo'          => 'Intestazione',
		'titolo'          => 'Titolo',
		'premio'          => 'Premio',
		'ruota'           => 'Ruota',
		'data_estrazione' => 'Giorno dell\'estrazione',
		'inizio_vendita'  => 'Ordini a partire dal',
		'estratto'        => 'Numero estratto (dopo l\'estrazione)',
	);
	?>
	<div class="wrap">
		<h1>Tabellone</h1>
		<?php if ( $salvato ) : ?>
			<div class="notice notice-success is-dismissible"><p>Impostazioni salvate.</p></div>
		<?php endif; ?>
		<?php if ( $messaggio ) : ?>
			<div class="notice notice-success is-dismissible"><p><?php echo esc_html( $messaggio ); ?></p></div>
		<?php endif; ?>

		<div class="ptab-no-stampa">
			<form method="post">
				<?php wp_nonce_field( 'paglias_tab_salva', 'paglias_tab_nonce' ); ?>
				<table class="form-table" role="presentation">
					<?php foreach ( $campi as $campo => $etichetta ) : ?>
						<tr>
							<th scope="row"><label for="ptab-<?php echo esc_attr( $campo ); ?>"><?php echo esc_html( $etichetta ); ?></label></th>
							<td>
								<?php if ( 'inizio_vendita' === $campo ) : ?>
									<input type="date" id="ptab-<?php echo esc_attr( $campo ); ?>" name="<?php echo esc_attr( $campo ); ?>" value="<?php echo esc_attr( $imp[ $campo ] ); ?>">
									<p class="description">Contano solo gli ordini completati, in lavorazione o in sospeso da questa data in poi: quelli delle lotterie passate restano fuori.</p>
								<?php elseif ( 'estratto' === $campo ) : ?>
									<input type="number" min="1" max="90" id="ptab-<?php echo esc_attr( $campo ); ?>" name="<?php echo esc_attr( $campo ); ?>" value="<?php echo esc_attr( $imp[ $campo ] ); ?>" class="small-text">
									<p class="description">Viene evidenziato in giallo. Lasciare vuoto finché non c'è l'estrazione.</p>
								<?php else : ?>
									<input type="text" class="regular-text" id="ptab-<?php echo esc_attr( $campo ); ?>" name="<?php echo esc_attr( $campo ); ?>" value="<?php echo esc_attr( $imp[ $campo ] ); ?>">
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</table>
				<p>
					<?php submit_button( 'Salva', 'primary', 'submit', false ); ?>
					<button type="button" class="button button-secondary" onclick="window.print()">Stampa / Salva PDF</button>
				</p>
			</form>
			<p>Nella pagina pubblica: shortcode <code>[paglias_tabellone]</code> (oppure <code>[paglias_tabellone nomi="no"]</code> per mostrare solo i numeri).</p>
		</div>

		<?php echo paglias_tab_html( true, $imp ); // phpcs:ignore WordPress.Security.EscapeOutput ?>

		<div class="ptab-no-stampa">
			<h2>Soldi</h2>
			<?php if ( ! $dati['persone'] ) : ?>
				<p>Nessun ordine dal <?php echo esc_html( $imp['inizio_vendita'] ); ?>.</p>
			<?php else : ?>
				<?php
				$tot = array( 'numeri' => 0, 'valore' => 0.0, 'totale' => 0.0, 'pagato' => 0.0 );
				foreach ( $dati['persone'] as $p ) {
					$tot['numeri'] += count( $p['numeri'] );
					$tot['valore'] += $p['valore'];
					$tot['totale'] += $p['totale'];
					$tot['pagato'] += $p['pagato'];
				}
				$num = 'style="text-align:right;white-space:nowrap"';
				?>
				<p>
					Incassato <strong><?php echo wp_kses_post( wc_price( $tot['pagato'] ) ); ?></strong>
					su <?php echo wp_kses_post( wc_price( $tot['totale'] ) ); ?>
					· da incassare <strong><?php echo wp_kses_post( wc_price( $tot['totale'] - $tot['pagato'] ) ); ?></strong>
					· omaggi a carico tuo <strong><?php echo wp_kses_post( wc_price( $tot['valore'] - $tot['totale'] ) ); ?></strong>
				</p>
				<table class="widefat striped ptab-soldi">
					<thead><tr>
						<th>Persona</th><th>Numeri</th><th <?php echo $num; ?>>Quanti</th>
						<th <?php echo $num; ?>>Valore</th><th <?php echo $num; ?>>Omaggio</th><th <?php echo $num; ?>>Da pagare</th>
						<th>Pagamento</th><th>Ordini</th><th>Stato</th>
					</tr></thead>
					<tbody>
					<?php
					foreach ( $dati['persone'] as $p ) :
						$residuo    = round( $p['totale'] - $p['pagato'], 2 );
						$da_pagare  = wp_list_pluck( array_filter( $p['ordini'], fn( $o ) => '' === $o['pagato'] ), 'id' );
						?>
						<tr class="<?php echo $residuo > 0 ? 'ptab-aperto' : 'ptab-chiuso'; ?>">
							<td><strong><?php echo esc_html( $p['nome'] ); ?></strong><br><small><?php echo esc_html( $p['email'] ); ?></small></td>
							<td><?php echo esc_html( implode( ', ', $p['numeri'] ) ); ?></td>
							<td <?php echo $num; ?>><?php echo count( $p['numeri'] ); ?></td>
							<td <?php echo $num; ?>><?php echo wp_kses_post( wc_price( $p['valore'] ) ); ?></td>
							<td <?php echo $num; ?>><?php echo $p['valore'] > $p['totale'] ? wp_kses_post( wc_price( $p['valore'] - $p['totale'] ) ) : ''; ?></td>
							<td <?php echo $num; ?>><?php echo wp_kses_post( wc_price( $p['totale'] ) ); ?></td>
							<td><?php echo esc_html( implode( ', ', $p['metodi'] ) ); ?></td>
							<td>
								<?php foreach ( $p['ordini'] as $o ) : ?>
									<div class="ptab-ordine">
										<a href="<?php echo esc_url( admin_url( 'post.php?post=' . $o['id'] . '&action=edit' ) ); ?>">#<?php echo (int) $o['id']; ?></a>
										<?php echo wp_kses_post( wc_price( $o['totale'] ) ); ?>
										<?php if ( '' !== $o['pagato'] ) : ?>
											<span class="ptab-ok" title="<?php echo esc_attr( 'Segnato il ' . mysql2date( 'd/m/Y H:i', $o['pagato'] ) ); ?>">✔ pagato</span>
											<?php paglias_tab_pulsante_pagamento( array( $o['id'] ), false, 'annulla', 'button-link' ); ?>
										<?php else : ?>
											<?php paglias_tab_pulsante_pagamento( array( $o['id'] ), true, 'Pagato' ); ?>
										<?php endif; ?>
									</div>
								<?php endforeach; ?>
							</td>
							<td>
								<?php if ( $residuo <= 0 ) : ?>
									<span class="ptab-ok">✔ Saldato</span>
								<?php else : ?>
									<span class="ptab-ko">Deve <?php echo wp_kses_post( wc_price( $residuo ) ); ?></span>
									<?php if ( count( $p['ordini'] ) > 1 && count( $da_pagare ) > 1 ) : ?>
										<br><?php paglias_tab_pulsante_pagamento( $da_pagare, true, 'Tutto pagato' ); ?>
									<?php endif; ?>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
					<tfoot><tr>
						<th colspan="2">Totale</th>
						<th <?php echo $num; ?>><?php echo (int) $tot['numeri']; ?></th>
						<th <?php echo $num; ?>><?php echo wp_kses_post( wc_price( $tot['valore'] ) ); ?></th>
						<th <?php echo $num; ?>><?php echo wp_kses_post( wc_price( $tot['valore'] - $tot['totale'] ) ); ?></th>
						<th <?php echo $num; ?>><?php echo wp_kses_post( wc_price( $tot['totale'] ) ); ?></th>
						<th colspan="2"></th>
						<th>Incassato <?php echo wp_kses_post( wc_price( $tot['pagato'] ) ); ?></th>
					</tr></tfoot>
				</table>
				<style>
					.ptab-soldi td { vertical-align: top; }
					.ptab-soldi .ptab-ordine { white-space: nowrap; margin-bottom: 4px; }
					.ptab-soldi .ptab-ok { color: #008a20; font-weight: 600; }
					.ptab-soldi .ptab-ko { color: #b32d2e; font-weight: 600; }
					.ptab-soldi tr.ptab-chiuso td { opacity: .75; }
				</style>
			<?php endif; ?>
		</div>
	</div>
	<style>
		/* In stampa esce solo il tabellone: impostazioni e Soldi restano a video. */
		@media print {
			#adminmenumain, #wpadminbar, #wpfooter, .notice, .ptab-no-stampa, .wrap > h1, #screen-meta-links, .update-nag { display: none !important; }
			#wpcontent, #wpbody-content, .wrap { margin: 0 !important; padding: 0 !important; }
			html.wp-toolbar { padding-top: 0 !important; }
		}
	</style>
	<?php
}

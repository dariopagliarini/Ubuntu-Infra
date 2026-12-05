<?php
/**
 * Plugin Name: Paglias Tabellone
 * Description: Tabellone della lotteria (numeri 1-90) costruito in tempo reale dagli ordini WooCommerce. Shortcode [paglias_tabellone] per la pagina pubblica, pagina WooCommerce → Tabellone per impostazioni, stampa in PDF e riepilogo dei soldi.
 * Version: 1.0.0
 * Author: Dario Pagliarini
 * Requires Plugins: woocommerce
 * Text Domain: paglias-tabellone
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const PAGLIAS_TAB_OPTION = 'paglias_tabellone';
const PAGLIAS_TAB_STATI  = array( 'wc-completed', 'wc-processing', 'wc-on-hold' );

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
	$chiave = 'paglias_tab_' . md5( $inizio_vendita . '|' . get_option( 'paglias_tab_versione', 1 ) );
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
				'nome'   => trim( $cognome . ' ' . $nome ),
				'email'  => $email,
				'numeri' => array(),
				'totale' => 0.0,
				'metodi' => array(),
				'ordini' => array(),
			);
		}
		$persone[ $chi ]['numeri']   = array_merge( $persone[ $chi ]['numeri'], $presi );
		$persone[ $chi ]['totale']  += (float) $ordine->get_total();
		$persone[ $chi ]['metodi'][] = $ordine->get_payment_method_title();
		$persone[ $chi ]['ordini'][] = $ordine->get_id();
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
.ptab{font-family:"Comic Sans MS","Comic Neue","Chalkboard SE",cursive;color:#000;background:#fff;max-width:1100px;margin:0 auto;padding:16px;box-sizing:border-box}
.ptab-scroll{overflow-x:auto}
.ptab-testa{display:grid;grid-template-columns:1fr 2fr 1fr;align-items:start;margin-bottom:12px}
.ptab-premio{font-size:18px;line-height:1.3}
.ptab-premio u{font-size:15px}
.ptab-titolo{text-align:center;font-size:30px;font-weight:bold;line-height:1.25}
.ptab-conteggio{text-align:right;font-size:30px;font-weight:bold}
.ptab table{border-collapse:collapse;width:100%;min-width:640px;table-layout:fixed;border:2px solid #000}
.ptab td{border:1px solid #000;text-align:center;vertical-align:top;height:62px;padding:4px 2px;overflow:hidden}
.ptab .n{display:block;font-size:28px;font-weight:bold;line-height:1.1}
.ptab .nome{display:block;font-size:13px;line-height:1.2;word-break:break-word}
.ptab td.estratto{background:#ff0}
.ptab-piede{text-align:center;font-size:17px;font-weight:bold;margin-top:14px}
.ptab-piede u{padding:0 12px;font-size:19px}
@media (max-width:700px){.ptab-titolo,.ptab-conteggio{font-size:20px}.ptab-premio{font-size:14px}}
@media print{
@page{size:A4 landscape;margin:8mm}
.ptab{max-width:none;padding:0;break-inside:avoid;page-break-inside:avoid}
.ptab-testa{margin-bottom:3mm}
.ptab-titolo,.ptab-conteggio{font-size:22pt}
.ptab-premio{font-size:13pt}
.ptab table{min-width:0}
.ptab td{height:14mm;padding:1mm 1px}
.ptab .n{font-size:20pt}
.ptab .nome{font-size:9.5pt}
.ptab td.estratto{-webkit-print-color-adjust:exact;print-color-adjust:exact}
.ptab-piede{margin-top:3mm;font-size:13pt}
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
	echo '<div class="ptab-premio"><u>1° ed unico premio</u>:<br>' . esc_html( $imp['premio'] ) . '</div>';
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
	echo '<div class="ptab-piede">1° numero estratto sulla ruota di <u>' . esc_html( $imp['ruota'] ) . '</u> il giorno <u>' . esc_html( $imp['data_estrazione'] ) . '</u></div>';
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

function paglias_tab_pagina_admin() {
	$salvato = paglias_tab_salva();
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
				<table class="widefat striped">
					<thead><tr><th>Persona</th><th>Email</th><th>Numeri</th><th style="text-align:right">Quanti</th><th style="text-align:right">Da pagare</th><th>Pagamento</th><th>Ordini</th></tr></thead>
					<tbody>
					<?php
					$tot_numeri = 0;
					$tot_euro   = 0.0;
					foreach ( $dati['persone'] as $p ) :
						$tot_numeri += count( $p['numeri'] );
						$tot_euro   += $p['totale'];
						?>
						<tr>
							<td><?php echo esc_html( $p['nome'] ); ?></td>
							<td><?php echo esc_html( $p['email'] ); ?></td>
							<td><?php echo esc_html( implode( ', ', $p['numeri'] ) ); ?></td>
							<td style="text-align:right"><?php echo count( $p['numeri'] ); ?></td>
							<td style="text-align:right"><?php echo wp_kses_post( wc_price( $p['totale'] ) ); ?></td>
							<td><?php echo esc_html( implode( ', ', $p['metodi'] ) ); ?></td>
							<td>
								<?php
								foreach ( $p['ordini'] as $id ) {
									echo '<a href="' . esc_url( admin_url( 'post.php?post=' . $id . '&action=edit' ) ) . '">#' . (int) $id . '</a> ';
								}
								?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
					<tfoot><tr><th colspan="3">Totale</th><th style="text-align:right"><?php echo (int) $tot_numeri; ?></th><th style="text-align:right"><?php echo wp_kses_post( wc_price( $tot_euro ) ); ?></th><th colspan="2"></th></tr></tfoot>
				</table>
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

<?php
/**
 * Astra Paglias Theme functions and definitions
 *
 * @link https://developer.wordpress.org/themes/basics/theme-functions/
 *
 * @package Astra Paglias
 * @since 1.0.0
 */

/**
 * Define Constants
 */
define( 'CHILD_THEME_ASTRA_PAGLIAS_VERSION', '1.0.0' );

/**
 * Enqueue styles
 */
function child_enqueue_styles() {
	wp_enqueue_style( 'astra-paglias-theme-css', get_stylesheet_directory_uri() . '/style.css', array('astra-theme-css'), CHILD_THEME_ASTRA_PAGLIAS_VERSION, 'all' );
}

add_action( 'wp_enqueue_scripts', 'child_enqueue_styles', 15 );
add_filter( 'astra_single_post_navigation_enabled', '__return_false' );

/**
 * Ordini accettati sulla fiducia: i numeri della lotteria sono del cliente
 * appena ordina, il pagamento arriva dopo. Bonifico e pagamento alla consegna
 * creano quindi l'ordine gia' "completato" al checkout, invece di "in sospeso".
 * Il cliente riceve solo l'email "ordine completato" (non quella "in attesa
 * del pagamento") e la scorta scende subito.
 *
 * Sostituisce il vecchio completamento sull'hook woocommerce_thankyou, che
 * scattava solo se il cliente arrivava a vedere la pagina di ringraziamento.
 */
function paglias_ordine_completato_subito( $status, $order ) {
	return 'completed';
}
add_filter( 'woocommerce_bacs_process_payment_order_status', 'paglias_ordine_completato_subito', 10, 2 );
add_filter( 'woocommerce_cod_process_payment_order_status', 'paglias_ordine_completato_subito', 10, 2 );

/**
 * Coordinate bancarie nelle email al cliente per gli ordini con bonifico.
 * WooCommerce le mette solo se l'ordine e' "in sospeso", che qui non succede
 * mai: senza questa funzione il cliente non riceverebbe l'IBAN. Se un ordine
 * fosse in sospeso non fa nulla, perche' le aggiunge gia' WooCommerce.
 */
add_action( 'woocommerce_email_before_order_table', 'paglias_bacs_details_in_email', 20, 4 );
function paglias_bacs_details_in_email( $order, $sent_to_admin, $plain_text, $email = null ) {
	if ( $sent_to_admin || ! $order || 'bacs' !== $order->get_payment_method() || $order->has_status( 'on-hold' ) ) {
		return;
	}
	if ( ! $email || ! in_array( $email->id, array( 'customer_on_hold_order', 'customer_processing_order', 'customer_completed_order' ), true ) ) {
		return;
	}
	$accounts = array_filter( (array) get_option( 'woocommerce_bacs_accounts', array() ) );
	if ( ! $accounts ) {
		return;
	}
	$fields  = array( 'account_name' => 'Intestatario', 'bank_name' => 'Banca', 'iban' => 'IBAN', 'bic' => 'BIC / SWIFT' );
	$causale = 'Ordine n. ' . $order->get_order_number();

	if ( $plain_text ) {
		echo "\nCOORDINATE PER IL BONIFICO\n";
		foreach ( $accounts as $account ) {
			foreach ( $fields as $key => $label ) {
				if ( ! empty( $account[ $key ] ) ) {
					echo $label . ': ' . wp_strip_all_tags( $account[ $key ] ) . "\n";
				}
			}
		}
		echo 'Causale: ' . $causale . "\n\n";
		return;
	}

	echo '<h2>Coordinate per il bonifico</h2><ul style="margin-bottom:24px">';
	foreach ( $accounts as $account ) {
		foreach ( $fields as $key => $label ) {
			if ( ! empty( $account[ $key ] ) ) {
				echo '<li>' . esc_html( $label ) . ': <strong>' . esc_html( $account[ $key ] ) . '</strong></li>';
			}
		}
	}
	echo '<li>Causale: <strong>' . esc_html( $causale ) . '</strong></li></ul>';
}

add_filter('woocommerce_enable_setup_wizard', '__return_false');
add_filter('woocommerce_prevent_automatic_wizard_redirect', '__return_true');

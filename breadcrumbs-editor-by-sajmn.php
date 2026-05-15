<?php
/**
 * Plugin Name: Breadcrumbs Editor by Sajmn
 * Description: Umožňuje vybrat primární kategorii produktu WooCommerce, která se zobrazí v drobečkové navigaci na frontendu.
 * Version: 1.0.0
 * Author: Sajmn
 * Text Domain: breadcrumbs-editor-sajmn
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Přímý přístup zakázán
}

/* ============================================================
   1. ADMIN – Přidání meta boxu na stránku editace produktu
   ============================================================ */

/**
 * Zaregistruje meta box na stránce editace produktu.
 */
add_action( 'add_meta_boxes', 'bes_add_primary_category_meta_box' );
function bes_add_primary_category_meta_box() {
    add_meta_box(
        'bes_primary_category',                  // ID meta boxu
        'Primární kategorie (drobečková navigace)', // Název zobrazený v adminu
        'bes_primary_category_meta_box_html',    // Callback funkce pro obsah
        'product',                               // Zobrazit jen u produktů
        'side',                                  // Umístění: postranní panel
        'default'                                // Priorita
    );
}

/**
 * Vykreslí HTML obsah meta boxu.
 *
 * @param WP_Post $post Aktuální produkt.
 */
function bes_primary_category_meta_box_html( $post ) {
    // Nonce pro bezpečnost formuláře
    wp_nonce_field( 'bes_save_primary_category', 'bes_nonce' );

    // Načteme aktuálně uloženou primární kategorii
    $saved_primary = get_post_meta( $post->ID, '_bes_primary_category', true );

    // Načteme všechny kategorie přiřazené tomuto produktu
    $terms = get_the_terms( $post->ID, 'product_cat' );

    if ( empty( $terms ) || is_wp_error( $terms ) ) {
        echo '<p>Produkt zatím nemá přiřazenou žádnou kategorii.<br>Uložte produkt s kategorií a poté se sem vraťte.</p>';
        return;
    }

    // Vyfiltrujeme jen "listové" kategorie (bez potomků přiřazených tomuto produktu)
    // – zobrazíme všechny pro jednoduchost a přehlednost
    echo '<p style="margin-bottom:8px;">Vyber kategorii, která se zobrazí v drobečkové navigaci:</p>';
    echo '<select name="bes_primary_category" id="bes_primary_category" style="width:100%;">';
    echo '<option value="">— Automaticky (výchozí WooCommerce) —</option>';

    foreach ( $terms as $term ) {
        $selected = selected( $saved_primary, $term->term_id, false );
        // Zobrazíme celou cestu kategorie pro přehlednost
        $ancestors = get_ancestors( $term->term_id, 'product_cat' );
        $path_parts = [];

        // Seřadíme předky od nejvyššího
        foreach ( array_reverse( $ancestors ) as $ancestor_id ) {
            $ancestor = get_term( $ancestor_id, 'product_cat' );
            if ( $ancestor && ! is_wp_error( $ancestor ) ) {
                $path_parts[] = $ancestor->name;
            }
        }
        $path_parts[] = $term->name;
        $label = implode( ' › ', $path_parts );

        echo '<option value="' . esc_attr( $term->term_id ) . '" ' . $selected . '>' . esc_html( $label ) . '</option>';
    }

    echo '</select>';
    echo '<p style="margin-top:8px;color:#666;font-size:11px;">Pokud nezvolíš žádnou, WooCommerce použije svou výchozí logiku (obvykle abecední pořadí).</p>';
}

/* ============================================================
   2. ADMIN – Uložení hodnoty při uložení produktu
   ============================================================ */

/**
 * Uloží vybranou primární kategorii jako post meta.
 *
 * @param int $post_id ID produktu.
 */
add_action( 'save_post_product', 'bes_save_primary_category' );
function bes_save_primary_category( $post_id ) {
    // Ověříme nonce
    if ( ! isset( $_POST['bes_nonce'] ) || ! wp_verify_nonce( $_POST['bes_nonce'], 'bes_save_primary_category' ) ) {
        return;
    }

    // Nepřepisujeme při autosave
    if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
        return;
    }

    // Ověříme oprávnění
    if ( ! current_user_can( 'edit_post', $post_id ) ) {
        return;
    }

    // Uložíme nebo smažeme hodnotu
    if ( isset( $_POST['bes_primary_category'] ) && $_POST['bes_primary_category'] !== '' ) {
        update_post_meta( $post_id, '_bes_primary_category', absint( $_POST['bes_primary_category'] ) );
    } else {
        delete_post_meta( $post_id, '_bes_primary_category' );
    }
}

/* ============================================================
   3. FRONTEND – Přepsání drobečkové navigace WooCommerce
   ============================================================ */

/**
 * Přepisuje WooCommerce breadcrumb tak, aby použil primární kategorii.
 *
 * WooCommerce používá filtr 'woocommerce_breadcrumb_defaults' a interní
 * třídu WC_Breadcrumb. Nejspolehlivější způsob je filtrovat hotové pole
 * breadcrumbs pomocí 'woocommerce_get_breadcrumb'.
 *
 * @param array $crumbs  Pole drobků: každý je [ 'název', 'url' ].
 * @param object $breadcrumb Instance WC_Breadcrumb.
 * @return array Upravené pole drobků.
 */
add_filter( 'woocommerce_get_breadcrumb', 'bes_override_breadcrumb', 20, 2 );
function bes_override_breadcrumb( $crumbs, $breadcrumb ) {
    // Spustíme pouze na stránce jednotlivého produktu
    if ( ! is_product() ) {
        return $crumbs;
    }

    global $post;

    // Načteme uloženou primární kategorii
    $primary_cat_id = get_post_meta( $post->ID, '_bes_primary_category', true );

    if ( empty( $primary_cat_id ) ) {
        // Žádná primární kategorie nastavena – necháme výchozí chování
        return $crumbs;
    }

    // Ověříme, že termín existuje
    $primary_term = get_term( $primary_cat_id, 'product_cat' );
    if ( ! $primary_term || is_wp_error( $primary_term ) ) {
        return $crumbs;
    }

    // Sestavíme celou cestu primární kategorie (předci + ona sama)
    $ancestors = get_ancestors( $primary_cat_id, 'product_cat' );
    $category_crumbs = [];

    // Předci od nejvyššího po nejnižšího
    foreach ( array_reverse( $ancestors ) as $ancestor_id ) {
        $ancestor = get_term( $ancestor_id, 'product_cat' );
        if ( $ancestor && ! is_wp_error( $ancestor ) ) {
            $category_crumbs[] = [
                $ancestor->name,
                get_term_link( $ancestor, 'product_cat' ),
            ];
        }
    }

    // Přidáme samotnou primární kategorii
    $category_crumbs[] = [
        $primary_term->name,
        get_term_link( $primary_term, 'product_cat' ),
    ];

    // Nové pole drobků:
    // 1. Zachováme první drobek (obvykle "Domů" / "Home" / "Shop")
    // 2. Vložíme cestu primární kategorie
    // 3. Přidáme název produktu (poslední drobek bez URL)
    $new_crumbs = [];

    // Domů (první položka)
    if ( ! empty( $crumbs[0] ) ) {
        $new_crumbs[] = $crumbs[0];
    }

    // Obchod / Shop – pokud WooCommerce přidává stránku obchodu jako druhý drobek
    // a není to rovnou kategorie, přidáme ho také
    if ( isset( $crumbs[1] ) && ! empty( $crumbs[1][1] ) ) {
        $shop_url = wc_get_page_permalink( 'shop' );
        if ( $crumbs[1][1] === $shop_url ) {
            $new_crumbs[] = $crumbs[1];
        }
    }

    // Kategorie (celá cesta)
    foreach ( $category_crumbs as $cat_crumb ) {
        $new_crumbs[] = $cat_crumb;
    }

    // Název produktu (poslední položka – bez URL)
    $new_crumbs[] = [ get_the_title( $post->ID ), '' ];

    return $new_crumbs;
}

/* ============================================================
   4. KOMPATIBILITA – podpora pro Yoast SEO Primary Category
   ============================================================ */

/**
 * Pokud máš nainstalovaný Yoast SEO, plugin také synchronizuje
 * primární kategorii do Yoast meta (_yoast_wpseo_primary_product_cat),
 * takže Yoast breadcrumbs také respektují volbu.
 *
 * @param int $post_id ID produktu.
 */
add_action( 'updated_post_meta', 'bes_sync_yoast_primary_category', 10, 4 );
add_action( 'added_post_meta',   'bes_sync_yoast_primary_category', 10, 4 );
function bes_sync_yoast_primary_category( $meta_id, $post_id, $meta_key, $meta_value ) {
    if ( $meta_key !== '_bes_primary_category' ) {
        return;
    }

    // Zkontrolujeme, zda je Yoast SEO aktivní
    if ( ! defined( 'WPSEO_VERSION' ) ) {
        return;
    }

    if ( ! empty( $meta_value ) ) {
        update_post_meta( $post_id, '_yoast_wpseo_primary_product_cat', absint( $meta_value ) );
    } else {
        delete_post_meta( $post_id, '_yoast_wpseo_primary_product_cat' );
    }
}

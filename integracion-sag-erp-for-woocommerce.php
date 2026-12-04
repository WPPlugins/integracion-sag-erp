<?php
/**
 * Plugin Name: Integración SAG ERP
 * Description: Connect WooCommerce orders to SAG ERP invoicing with variation units, two-stage discounts, JSON previews, and transmission diagnostics. Requires SAG API access.
 * Version: 1.7.8
 * Author: SAG ERP
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 7.0
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: integracion-sag-erp-for-woocommerce
 */

defined( 'ABSPATH' ) || exit;

define( 'PYA_SAG15_OPTION', 'pya_sag15_settings' );
define( 'PYA_SAG15_MAX_DETALLES', 1000 );

/**
 * Campos de encabezado configurables por empresa.
 * Las claves coinciden exactamente con las del JSON aceptado como diseño SAG.
 * Mantener esta lista centralizada permite agregar campos sin alterar el CRUD.
 */
function pya_sag15_header_fields() {
    return array(
        'ka_nl_tercero_creador' => array(
            'label' => 'Código del creador del documento', 'default' => '',
            'kind' => 'positive_integer', 'description' => 'Identificador del tercero creador en SAG (ej.: 2869).',
        ),
        'codigoFuente' => array(
            'label' => 'Código fuente', 'default' => '', 'kind' => 'text',
            'description' => 'Ej.: FR.',
        ),
        'codigoFuenteRecibo' => array(
            'label' => 'Código fuente recibo', 'default' => '', 'kind' => 'text',
            'description' => 'Ej.: R1.',
        ),
        'prefijo' => array(
            'label' => 'Prefijo', 'default' => '', 'kind' => 'text',
            'description' => 'Prefijo de facturación configurado en SAG.',
        ),
        'ka_ni_zona' => array(
            'label' => 'Código de zona', 'default' => '', 'kind' => 'positive_integer',
            'description' => 'Identificador numérico de zona (ej.: 1).',
        ),
        'nitVendedor' => array(
            'label' => 'NIT del vendedor', 'default' => '', 'kind' => 'text',
            'description' => 'Se envía como texto para conservar ceros a la izquierda.',
        ),
        'codigoCuentaBanco' => array(
            'label' => 'Código cuenta banco', 'default' => '', 'kind' => 'text',
            'description' => 'Código de cuenta en SAG. No se interpreta como número.',
        ),
        'moneda' => array(
            'label' => 'Moneda SAG', 'default' => '', 'kind' => 'text',
            'description' => 'Nombre de moneda utilizado en SAG, ej.: PESOS. No convierte divisas.',
        ),
        'realizarCommit' => array(
            'label' => 'Realizar commit', 'default' => 'N', 'kind' => 'yes_no',
            'description' => 'S: registrar factura. N: sólo configuración; con N no se habilita el envío automático.',
        ),
        'numeroDocumento' => array(
            'label' => 'Número de documento', 'default' => '0', 'kind' => 'nonnegative_integer',
            'description' => '0: permite que SAG asigne el número según su configuración.',
        ),
        'formaPago' => array(
            'label' => 'Forma de pago', 'default' => '', 'kind' => 'text',
            'description' => 'Ej.: CONTADO.',
        ),
        'loginUsuario' => array(
            'label' => 'Usuario SAG (correo)', 'default' => '', 'kind' => 'email',
            'description' => 'Login autorizado para crear documentos en SAG.',
        ),
        'movimientoId' => array(
            'label' => 'ID del movimiento', 'default' => '1', 'kind' => 'positive_integer',
            'description' => 'También se usará en cada movimientoDetalle.movimientoId.',
        ),
    );
}

/** Valida entradas del encabezado. No guarda ni sustituye valores erróneos. */
function pya_sag15_clean_header_field( $raw, $spec ) {
    if ( ! is_scalar( $raw ) ) {
        return new WP_Error( 'pya_sag_field', 'Se esperaba un valor de texto o numérico.' );
    }
    $value = trim( (string) $raw );
    if ( '' === $value ) {
        return new WP_Error( 'pya_sag_field', 'El valor no puede estar vacío.' );
    }
    if ( in_array( $spec['kind'], array( 'positive_integer', 'nonnegative_integer' ), true ) ) {
        // Evita enteros negativos, decimales y desbordamiento de INT en SAG.
        if ( ! preg_match( '/^\d{1,10}$/D', $value ) || (float) $value > 2147483647
             || ( 'positive_integer' === $spec['kind'] && (int) $value < 1 ) ) {
            return new WP_Error( 'pya_sag_field', 'Debe ser un entero válido' . ( 'positive_integer' === $spec['kind'] ? ' mayor que cero.' : ' mayor o igual a cero.' ) );
        }
        return (string) (int) $value;
    }
    if ( 'yes_no' === $spec['kind'] ) {
        $value = strtoupper( $value );
        return in_array( $value, array( 'S', 'N' ), true )
            ? $value : new WP_Error( 'pya_sag_field', 'Selecciona S o N.' );
    }
    if ( 'email' === $spec['kind'] ) {
        $value = sanitize_email( $value );
        return is_email( $value ) ? $value : new WP_Error( 'pya_sag_field', 'Introduce un correo válido.' );
    }
    $value = sanitize_text_field( $value );
    return ( '' !== $value && strlen( $value ) <= 120 )
        ? $value : new WP_Error( 'pya_sag_field', 'El texto es obligatorio y no puede superar 120 caracteres.' );
}

/** Convierte la configuración ya validada al tipo requerido por el JSON. */
function pya_sag15_header_movement_values( $settings ) {
    $result = array();
    foreach ( pya_sag15_header_fields() as $key => $spec ) {
        $value = isset( $settings[ $key ] ) ? $settings[ $key ] : $spec['default'];
        $result[ $key ] = in_array( $spec['kind'], array( 'positive_integer', 'nonnegative_integer' ), true )
            ? (int) $value : (string) $value;
    }
    return $result;
}

// Usa el CRUD de WooCommerce; no accede a tablas de pedidos directamente.
add_action( 'before_woocommerce_init', function () {
    if ( class_exists( '\\Automattic\\WooCommerce\\Utilities\\FeaturesUtil' ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
    }
} );

function pya_sag15_settings() {
    $defaults = array(
        'enabled'            => 'no',
        'endpoint'           => 'https://wssagrest.azurewebsites.net/InsercionSag',
        'token'              => '',
        'attribute'          => 'cantidad',
        'attribute_aliases'  => '', // Compatible con configuraciones existentes
        'auto_units_mode'   => 'unique', // Detecta el atributo de cada variación sin administrar una lista
        'trigger'            => 'completed', // Se conserva el comportamiento de instalaciones existentes; el administrador puede elegir 'both'.
        'nit_meta'           => '_billing_wooccm10',
        'bodega'             => '01',
        'observations_tpl'  => 'Se compró por WooCommerce {productos_variacion}. Pedido #{pedido}.',
        'contract_confirmed' => 'no',
    );
    // En versiones anteriores no existían estos ajustes: se completan sus defaults
    // sin tocar los ajustes (token, URL, atributo, etc.) que ya tenía la empresa.
    foreach ( pya_sag15_header_fields() as $key => $spec ) {
        $defaults[ $key ] = $spec['default'];
    }
    $saved = get_option( PYA_SAG15_OPTION, array() );
    $saved = is_array( $saved ) ? $saved : array();
    // 1.7.6: actualizar únicamente la plantilla ORIGINAL por defecto. Si la
    // empresa personalizó las observaciones, respetar exactamente su texto.
    // No reescribe el ajuste guardado hasta que el administrador pulse Guardar.
    if ( isset( $saved['observations_tpl'] ) &&
         'Compra por WooCommerce y enviado por la integración. Pedido #{pedido}.{resumen_variaciones}' === $saved['observations_tpl'] ) {
        $saved['observations_tpl'] = $defaults['observations_tpl'];
    }
    // Si se actualiza desde 1.5.0 y el destino estaba vacío, se precarga
    // la ruta suministrada, SIN habilitar el envío real y SIN guardar token.
    if ( ! isset( $saved['endpoint'] ) || '' === trim( (string) $saved['endpoint'] ) ) {
        $saved['endpoint'] = $defaults['endpoint'];
    }
    return wp_parse_args( $saved, $defaults );
}

/**
 * Genera una lista de slugs de atributos capaces de indicar unidades físicas.
 * Conserva el atributo primario de versiones anteriores y admite varios alias
 * configurados una sola vez para toda la tienda (Facturas, BI, API, etc.).
 */
function sag_erp_unit_attribute_slugs( $settings ) {
    $names = array( isset( $settings['attribute'] ) ? $settings['attribute'] : 'cantidad' );
    $extra = isset( $settings['attribute_aliases'] ) && is_string( $settings['attribute_aliases'] )
        ? $settings['attribute_aliases'] : '';
    $names = array_merge( $names, preg_split( '/[\r\n,;]+/', $extra ) );
    $slugs = array();
    foreach ( $names as $name ) {
        if ( ! is_scalar( $name ) ) {
            continue;
        }
        $slug = sanitize_title( trim( (string) $name ) );
        $slug = preg_replace( '/^pa_/', '', $slug );
        if ( '' !== $slug && preg_match( '/^[a-z0-9_-]+$/D', $slug ) ) {
            $slugs[] = $slug;
        }
    }
    return array_values( array_unique( $slugs ) );
}

function pya_sag15_valid_endpoint( $endpoint ) {
    $url = wp_parse_url( $endpoint );
    if ( ! is_array( $url ) || ! isset( $url['scheme'], $url['host'], $url['path'] )
         || 'https' !== strtolower( $url['scheme'] )
         || isset( $url['user'] ) || isset( $url['pass'] )
         || isset( $url['fragment'] ) || isset( $url['query'] ) || isset( $url['port'] )
         || false !== stripos( $url['path'], '/swagger' ) || '/' === $url['path'] ) {
        return false;
    }
    $host = strtolower( $url['host'] );
    if ( 'localhost' === $host || '.localhost' === substr( $host, -10 ) ) {
        return false;
    }
    // URL HTTPS de cada empresa: el POST posterior usa wp_safe_remote_post()
    // para que WordPress aplique las comprobaciones de destino seguro.
    if ( filter_var( $host, FILTER_VALIDATE_IP )
         && ! filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
        return false;
    }
    return true;
}

function pya_sag15_admin_menu() {
    if ( class_exists( 'WooCommerce' ) ) {
        add_submenu_page( 'woocommerce', 'Integración SAG', 'Integración SAG', 'manage_options', 'pya-sag15', 'pya_sag15_admin_page' );
    }
}
add_action( 'admin_menu', 'pya_sag15_admin_menu', 30 );

function pya_sag15_save_settings() {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( 'No tienes permisos para cambiar la configuración SAG.' );
    }
    check_admin_referer( 'pya_sag15_save_settings' );
    $old = pya_sag15_settings();
    // El nonce se verifica arriba. Cada valor se vuelve a validar segun su campo.
    // map_deep sanitiza tambien posibles arrays anidados sin perder saltos de linea
    // de la plantilla de observaciones.
    $raw = isset( $_POST['pya_sag15'] ) && is_array( $_POST['pya_sag15'] )
        ? map_deep( wp_unslash( $_POST['pya_sag15'] ), 'sanitize_textarea_field' ) : array();
    $new = $old;
    $new['enabled'] = ! empty( $raw['enabled'] ) ? 'yes' : 'no';
    $new['contract_confirmed'] = ! empty( $raw['contract_confirmed'] ) ? 'yes' : 'no';
    $new['endpoint'] = isset( $raw['endpoint'] ) ? trim( esc_url_raw( (string) $raw['endpoint'] ) ) : '';
    // El atributo heredado ya no aparece en la interfaz; mantenerlo sin cambios.
    // Asi siguen funcionando pedidos y tiendas configurados en versiones previas.
    $slug = isset( $raw['attribute'] ) && is_scalar( $raw['attribute'] )
        ? sanitize_title( (string) $raw['attribute'] ) : (string) $old['attribute'];
    $new['attribute'] = $slug ? $slug : (string) $old['attribute'];
    if ( array_key_exists( 'attribute_aliases', $raw ) ) {
    // Compatibilidad con formularios antiguos: los alias ya guardados se conservan sin mostrarse.
    // Admite una entrada por línea o separadas por comas / punto y coma.
    $aliases = isset( $raw['attribute_aliases'] ) && is_scalar( $raw['attribute_aliases'] )
        ? (string) $raw['attribute_aliases'] : '';
    if ( strlen( $aliases ) > 2500 ) {
        wp_safe_redirect( add_query_arg( array( 'page' => 'pya-sag15', 'pya_sag15_notice' => 'invalid_attributes' ), admin_url( 'admin.php' ) ) );
        exit;
    }
    $aliases = preg_split( '/[\r\n,;]+/', $aliases );
    $clean_aliases = array();
    foreach ( $aliases as $alias ) {
        $clean_alias = sanitize_title( trim( $alias ) );
        $clean_alias = preg_replace( '/^pa_/', '', $clean_alias );
        if ( '' !== $clean_alias && strlen( $clean_alias ) <= 120 && preg_match( '/^[a-z0-9_-]+$/D', $clean_alias ) ) {
            $clean_aliases[] = $clean_alias;
        }
    }
    $clean_aliases = array_values( array_unique( $clean_aliases ) );
    if ( count( $clean_aliases ) > 30 ) {
        wp_safe_redirect( add_query_arg( array( 'page' => 'pya-sag15', 'pya_sag15_notice' => 'invalid_attributes' ), admin_url( 'admin.php' ) ) );
        exit;
    }
    $new['attribute_aliases'] = implode( "\n", $clean_aliases );
    }
    $new['auto_units_mode'] = isset( $raw['auto_units_mode'] ) && in_array( $raw['auto_units_mode'], array( 'unique', 'named', 'off' ), true )
        ? $raw['auto_units_mode'] : 'unique';
    $new['bodega'] = isset( $raw['bodega'] ) && is_scalar( $raw['bodega'] )
        ? sanitize_text_field( trim( (string) $raw['bodega'] ) ) : $old['bodega'];
    if ( '' === $new['bodega'] || strlen( $new['bodega'] ) > 30 ) {
        wp_safe_redirect( add_query_arg( array( 'page' => 'pya-sag15', 'pya_sag15_notice' => 'invalid_bodega' ), admin_url( 'admin.php' ) ) );
        exit;
    }
    $new['nit_meta'] = isset( $raw['nit_meta'] )
        ? sanitize_text_field( (string) $raw['nit_meta'] ) : '_billing_wooccm10';
    if ( '' === $new['nit_meta'] ) {
        $new['nit_meta'] = '_billing_wooccm10';
    }
    $new['trigger'] = isset( $raw['trigger'] ) && in_array( $raw['trigger'], array( 'processing', 'completed', 'both' ), true )
        ? $raw['trigger'] : 'completed';
    // Plantilla sin ejecución de código, únicamente marcadores autorizados.
    $template = isset( $raw['observations_tpl'] ) && is_scalar( $raw['observations_tpl'] )
        ? sanitize_textarea_field( (string) $raw['observations_tpl'] ) : $old['observations_tpl'];
    if ( '' === trim( $template ) || strlen( $template ) > 1000 ) {
        wp_safe_redirect( add_query_arg( array( 'page' => 'pya-sag15', 'pya_sag15_notice' => 'invalid_observations' ), admin_url( 'admin.php' ) ) );
        exit;
    }
    $new['observations_tpl'] = $template;
    // Campos de encabezado editables en esta misma pantalla; ante un dato
    // inválido no sobrescribimos la configuración que ya funciona.
    foreach ( pya_sag15_header_fields() as $key => $spec ) {
        $posted = array_key_exists( $key, $raw ) ? $raw[ $key ] : $old[ $key ];
        $value = pya_sag15_clean_header_field( $posted, $spec );
        if ( is_wp_error( $value ) ) {
            wp_safe_redirect( add_query_arg( array(
                'page' => 'pya-sag15',
                'pya_sag15_notice' => 'invalid_header',
                'pya_sag15_field' => $key,
            ), admin_url( 'admin.php' ) ) );
            exit;
        }
        $new[ $key ] = $value;
    }
    if ( ! empty( $raw['clear_token'] ) ) {
        $new['token'] = '';
    } elseif ( isset( $raw['token'] ) && '' !== trim( (string) $raw['token'] ) ) {
        $new['token'] = sanitize_text_field( trim( (string) $raw['token'] ) );
    }

    $ok = pya_sag15_valid_endpoint( $new['endpoint'] ) && '' !== $new['token']
        && 'yes' === $new['contract_confirmed'] && 'S' === $new['realizarCommit'];
    if ( 'yes' === $new['enabled'] && ! $ok ) {
        $new['enabled'] = 'no';
        $notice = 'incomplete';
    } else {
        $notice = 'saved';
    }
    if ( false === get_option( PYA_SAG15_OPTION, false ) ) {
        add_option( PYA_SAG15_OPTION, $new, '', 'no' );
    } else {
        update_option( PYA_SAG15_OPTION, $new, false );
    }
    wp_safe_redirect( add_query_arg( array( 'page' => 'pya-sag15', 'pya_sag15_notice' => $notice ), admin_url( 'admin.php' ) ) );
    exit;
}
add_action( 'admin_post_pya_sag15_save', 'pya_sag15_save_settings' );


/**
 * V1.7.5: Prevenir cacheo del resultado del formulario POST de revelación.
 * El formulario NO consulta el token por AJAX, para evitar bloqueos 403 de
 * algunas configuraciones de firewall/admin-ajax.php. No cambia permisos.
 */
function sag_erp_no_cache_token_reveal() {
    $page = isset( $_GET['page'] ) && is_string( $_GET['page'] )
        ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
    // Set no-cache headers for admin POST responses. This does not read or process
    // form fields; the separate token-reveal handler verifies its nonce first.
    if ( 'pya-sag15' === $page && 'POST' === ( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '' ) ) {
        nocache_headers();
    }
}
add_action( 'admin_init', 'sag_erp_no_cache_token_reveal', 5 );

/** JavaScript exclusivo de la página de SAG; mantiene el token oculto tras 20 s. */
function sag_erp_enqueue_admin_token_script( $hook_suffix ) {
    if ( 'woocommerce_page_pya-sag15' !== $hook_suffix ) {
        return;
    }
    wp_enqueue_script(
        'sag-erp-token-reveal',
        plugin_dir_url( __FILE__ ) . 'assets/js/token-reveal.js',
        array(),
        '1.7.5',
        true
    );
}
add_action( 'admin_enqueue_scripts', 'sag_erp_enqueue_admin_token_script' );

function pya_sag15_admin_page() {
    if ( ! current_user_can( 'manage_options' ) ) {
        return;
    }
    $s = pya_sag15_settings();
    $active = 'yes' === $s['enabled'];
    $sag_reveal_token = false;
    $sag_reveal_error = '';
    // El secreto nunca se carga en un GET ni en el HTML inicial. Sólo en un
    // POST explícito del administrador, validado contra su sesión y nonce.
    if ( 'POST' === ( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '' )
         && isset( $_POST['pya_sag15_reveal_requested'] ) ) {
        $reveal_nonce = isset( $_POST['pya_sag15_reveal_nonce'] ) && is_string( $_POST['pya_sag15_reveal_nonce'] )
            ? sanitize_text_field( wp_unslash( $_POST['pya_sag15_reveal_nonce'] ) ) : '';
        if ( ! wp_verify_nonce( $reveal_nonce, 'pya_sag15_reveal_token' ) ) {
            $sag_reveal_error = 'La validación de seguridad caducó o falló. Recarga esta página e inténtalo de nuevo.';
        } elseif ( ! isset( $s['token'] ) || ! is_string( $s['token'] ) || '' === $s['token'] ) {
            $sag_reveal_error = 'No hay ningún token guardado en la configuración.';
        } else {
            $sag_reveal_token = true;
        }
    }
    ?>
    <div class="wrap">
      <h1>Integración SAG ERP (v1.7.8)</h1>
      <?php
      $notice = isset( $_GET['pya_sag15_notice'] ) ? sanitize_key( wp_unslash( $_GET['pya_sag15_notice'] ) ) : '';
      if ( 'invalid_bodega' === $notice ) {
          echo '<div class="notice notice-error is-dismissible"><p>El código de bodega es obligatorio y no puede superar 30 caracteres.</p></div>';
      } elseif ( 'invalid_attributes' === $notice ) {
          echo '<div class="notice notice-error is-dismissible"><p>Se recibieron atributos heredados inválidos. Recarga la página y guarda nuevamente.</p></div>';
      } elseif ( 'invalid_observations' === $notice ) {
          echo '<div class="notice notice-error is-dismissible"><p>La plantilla de observaciones debe tener entre 1 y 1000 caracteres.</p></div>';
      } elseif ( 'invalid_header' === $notice ) {
          $field = isset( $_GET['pya_sag15_field'] ) ? sanitize_key( wp_unslash( $_GET['pya_sag15_field'] ) ) : '';
          $fields = pya_sag15_header_fields();
          $field_label = isset( $fields[ $field ] ) ? $fields[ $field ]['label'] : 'encabezado SAG';
          echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( 'No se guardó la configuración: valor inválido en ' . $field_label . '. Revisa el dato e inténtalo de nuevo.' ) . '</p></div>';
      } elseif ( 'saved' === $notice || 'incomplete' === $notice ) {
          echo '<div class="notice ' . ( 'saved' === $notice ? 'notice-success' : 'notice-warning' ) . ' is-dismissible"><p>' . esc_html( 'saved' === $notice
              ? 'Configuración guardada.'
              : 'Configuración guardada, pero el envío real sigue desactivado: falta URL válida, token, confirmación del contrato REST o realizarCommit=S.' ) . '</p></div>';
      }
      ?>
      <p><strong>Estado:</strong> <?php echo $active ? '<span style="color:green">Envío real habilitado</span>' : '<span>Modo seguro: no envía facturas</span>'; ?>.</p>
      <p>La URL de inserción está precargada. Debes pegar tu token una sola vez en esta pantalla y guardar; no se incluye dentro del ZIP por seguridad. La previsualización no requiere token ni envío. Al activar el plugin <strong>no</strong> se envían pedidos antiguos automáticamente. <strong>Si migras desde el plugin con carpeta antigua, desactívalo antes de activar éste para evitar funciones duplicadas.</strong></p>
      <form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
        <input type="hidden" name="action" value="pya_sag15_save">
        <?php wp_nonce_field( 'pya_sag15_save_settings' ); ?>
        <table class="form-table" role="presentation">
          <tr><th scope="row"><label for="pya_sag15_endpoint">URL POST inserción SAG REST</label></th><td>
            <input name="pya_sag15[endpoint]" id="pya_sag15_endpoint" class="regular-text" type="url" placeholder="https://wssagrest.azurewebsites.net/RUTA_POST" value="<?php echo esc_attr( $s['endpoint'] ); ?>">
            <p class="description">La ruta <code>https://wssagrest.azurewebsites.net/InsercionSag</code> ya está precargada. Se exige HTTPS; cada empresa puede usar su propia URL pública SAG. <strong>La existencia de la ruta no confirma el contrato del cuerpo JSON.</strong></p>
          </td></tr>
          <tr><th scope="row"><label for="pya_sag15_token">Token privado</label></th><td>
            <input name="pya_sag15[token]" id="pya_sag15_token" class="regular-text" type="password" value="" autocomplete="new-password" placeholder="<?php echo $s['token'] ? esc_attr( 'Guardado (dejar vacío para conservar)' ) : esc_attr( 'Pega el token aquí' ); ?>">
            <p class="description"><?php echo $s['token'] ? 'Hay un token guardado. Puedes visualizarlo temporalmente para comprobarlo.' : 'No hay token guardado.'; ?></p>
            <?php if ( $s['token'] ) : ?>
              <div id="pya-sag-token-review" style="margin-top:10px;max-width:660px">
                <label for="pya-sag-stored-token"><strong>Token almacenado (solo administradores)</strong></label><br>
                <input id="pya-sag-stored-token" class="regular-text" type="<?php echo $sag_reveal_token ? 'text' : 'password'; ?>" readonly value="<?php echo $sag_reveal_token ? esc_attr( $s['token'] ) : ''; ?>" autocomplete="off" spellcheck="false" placeholder="Pulsa Mostrar token guardado" style="margin-top:5px;max-width:100%;" aria-label="Token SAG almacenado">
                <button type="submit" form="pya-sag-reveal-token-form" name="pya_sag15_reveal_requested" value="1" id="pya-sag-token-show" class="button button-secondary" <?php echo $sag_reveal_token ? 'hidden' : ''; ?>>Mostrar token guardado</button>
                <button type="button" id="pya-sag-token-hide" class="button button-secondary" <?php echo $sag_reveal_token ? '' : 'hidden'; ?>>Ocultar token</button>
                <p id="pya-sag-token-status" class="description" role="status" aria-live="polite"><?php echo esc_html( $sag_reveal_token ? 'Token visible durante 20 segundos. No compartas capturas con esta credencial.' : 'La consulta utiliza un formulario administrativo protegido, sin AJAX. El token sólo se muestra tras solicitarlo.' ); ?></p>
                <?php if ( $sag_reveal_error ) : ?>
                  <p class="notice notice-error" role="alert"><?php echo esc_html( $sag_reveal_error ); ?></p>
                <?php endif; ?>
              </div>
            <?php endif; ?>
            <p style="margin-top:10px"><label><input type="checkbox" name="pya_sag15[clear_token]" value="1"> Borrar token guardado</label></p>
          </td></tr>
          <tr><th scope="row"><label for="sag_erp_auto_units">Detección automática de unidades</label></th><td>
            <select id="sag_erp_auto_units" name="pya_sag15[auto_units_mode]">
              <option value="unique" <?php selected( $s['auto_units_mode'], 'unique' ); ?>>Automática: nombre de cantidad o único atributo numérico</option>
              <option value="named" <?php selected( $s['auto_units_mode'], 'named' ); ?>>Conservadora: sólo nombres que indican unidades</option>
              <option value="off" <?php selected( $s['auto_units_mode'], 'off' ); ?>>Desactivada: usar únicamente la configuración previa o el factor por variación</option>
            </select>
            <p class="description">Recomendado para catálogos con muchos productos: el plugin lee <strong>los atributos de cada variación vendida</strong>, sin asociar productos manualmente. Si hay valores numéricos ambiguos, o nombres como talla o calibre, detiene el documento para evitar cantidades incorrectas. La opción «único atributo numérico» debe probarse antes de activar envíos: un número aislado también podría representar otra propiedad del producto. Cada línea del pedido se calcula de forma independiente.</p>
          </td></tr>
          <?php // Atributo y alias heredados se conservan internamente sin mostrarse en la interfaz. ?>
          <tr><th scope="row"><label for="sag_erp_bodega">Código de bodega SAG</label></th><td>
            <input name="pya_sag15[bodega]" id="sag_erp_bodega" class="regular-text" type="text" maxlength="30" required value="<?php echo esc_attr( $s['bodega'] ); ?>">
            <p class="description">Código de bodega enviado en cada <code>movimientoDetalle.bodega</code>. Valor actual predeterminado: 01; cada empresa debe verificarlo en SAG.</p>
          </td></tr>
          <tr><th scope="row"><label for="pya_sag15_nit">Metadato de NIT o cédula</label></th><td>
            <input name="pya_sag15[nit_meta]" id="pya_sag15_nit" type="text" value="<?php echo esc_attr( $s['nit_meta'] ); ?>">
            <p class="description">Clave del metadato del pedido que contiene el <strong>NIT o cédula</strong> del comprador. Por defecto <code>_billing_wooccm10</code>. El identificador se envía al campo <code>nit</code> de SAG; confirma el formato aceptado por tu ERP.</p>
          </td></tr>
          <tr><th scope="row"><label for="pya_sag15_trigger">Estado disparador</label></th><td>
            <select id="pya_sag15_trigger" name="pya_sag15[trigger]">
              <option value="completed" <?php selected( $s['trigger'], 'completed' ); ?>>Completado</option>
              <option value="processing" <?php selected( $s['trigger'], 'processing' ); ?>>Procesando</option>
              <option value="both" <?php selected( $s['trigger'], 'both' ); ?>>Procesando o Completado (una sola vez)</option>
            </select>
            <p class="description"><strong>Recomendación:</strong> elige «Procesando» para facturar cuando WooCommerce confirme el pago y pase a ese estado, o «Completado» si prefieres esperar. «Procesando o Completado» atiende el primer estado que ocurra. Sólo se registra el/los hook(s) elegidos; la marca de confirmación y el bloqueo tras intentos no confirmados evitan un segundo POST. Cambiar esta opción no envía automáticamente pedidos que ya tenían el estado.</p>
          </td></tr>
        </table>
        <h2>Observaciones del documento</h2>
        <p>Personaliza el texto enviado en <code>movimiento.observaciones</code>. Los marcadores se sustituyen con datos del pedido. Previsualiza un pedido existente para comprobar el resultado; no se envía nada al ERP.</p>
        <table class="form-table" role="presentation"><tr>
          <th scope="row"><label for="sag_observations_tpl">Plantilla de observaciones</label></th>
          <td><textarea id="sag_observations_tpl" class="large-text" rows="3" maxlength="1000" name="pya_sag15[observations_tpl]"><?php echo esc_textarea( $s['observations_tpl'] ); ?></textarea>
          <p class="description"><strong>Variable recomendada:</strong> <code>{productos_variacion}</code> muestra automáticamente la cantidad de la variación y el nombre del artículo tal como figura en el pedido. Ejemplo: <code>Se compró por WooCommerce {productos_variacion}. Pedido #{pedido}.</code> → «Se compró por WooCommerce 2.000 facturas electrónicas. Pedido #1234.»<br>
          <strong>Varias unidades:</strong> «2 x 2.000 facturas electrónicas». <strong>Varios productos:</strong> los artículos se separan por punto y coma. Para productos simples se utiliza la cantidad comercial comprada.<br>
          <strong>Otras variables:</strong> <code>{pedido}</code>, <code>{fecha_pedido}</code>, <code>{variaciones}</code>, <code>{resumen_variaciones}</code>, <code>{items}</code>, <code>{cantidad_total}</code>, <code>{cantidad_items}</code>. Las variables existentes siguen disponibles. Si personalizaste la plantilla anterior, reemplázala manualmente por la nueva cuando lo desees.</p></td>
        </tr></table>
        <h2>Unidades SAG por variación</h2>
        <p>Para cada línea, el plugin determina las unidades según esta prioridad: (1) valor guardado al comprar, (2) factor explícito de la variación, (3) atributos preferidos configurados arriba y (4) detección automática de la variación seleccionada. No cambia nombres de productos, no necesita <code>VARSAG</code> y no comparte cantidades entre artículos. Un valor ambiguo exige revisión antes de facturar.</p>
        <h2>Servicio externo y privacidad</h2>
        <p>Al habilitar el envío, el administrador autoriza las solicitudes HTTPS al servicio SAG configurado. Se envían los datos requeridos para generar facturas, incluidos NIT del comprador, fecha, códigos de artículos, cantidades, precios y descuentos. No se envía información durante una simple previsualización. Consulta la política de tratamiento de datos del proveedor SAG antes de activarlo.</p>
        <h2>Encabezado SAG — valores configurables por empresa</h2>
        <p>Cada cambio guardado aquí se refleja en el encabezado <code>movimiento</code> del JSON y en las próximas facturas. La previsualización también usa estos ajustes. Las instalaciones nuevas deben completar sus propios códigos SAG; las configuraciones ya guardadas se conservan.</p>
        <table class="form-table" role="presentation">
          <?php foreach ( pya_sag15_header_fields() as $key => $spec ) : ?>
          <tr>
            <th scope="row"><label for="pya_sag15_header_<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $spec['label'] ); ?></label></th>
            <td>
              <?php if ( 'yes_no' === $spec['kind'] ) : ?>
                <select name="pya_sag15[<?php echo esc_attr( $key ); ?>]" id="pya_sag15_header_<?php echo esc_attr( $key ); ?>">
                  <option value="S" <?php selected( $s[ $key ], 'S' ); ?>>S — Sí</option>
                  <option value="N" <?php selected( $s[ $key ], 'N' ); ?>>N — No</option>
                </select>
              <?php else : ?>
                <input type="<?php echo 'email' === $spec['kind'] ? 'email' : 'text'; ?>"
                  name="pya_sag15[<?php echo esc_attr( $key ); ?>]"
                  id="pya_sag15_header_<?php echo esc_attr( $key ); ?>"
                  value="<?php echo esc_attr( $s[ $key ] ); ?>"
                  class="regular-text" required>
              <?php endif; ?>
              <p class="description"><?php echo esc_html( $spec['description'] ); ?> JSON: <code><?php echo esc_html( $key ); ?></code>.</p>
            </td>
          </tr>
          <?php endforeach; ?>
        </table>
        <h2>Activación y confirmación del servicio</h2>
        <table class="form-table" role="presentation">
          <tr><th scope="row">Confirmación de integración</th><td>
            <label><input type="checkbox" name="pya_sag15[contract_confirmed]" value="1" <?php checked( $s['contract_confirmed'], 'yes' ); ?>> He verificado en Swagger la ruta POST y que acepta el JSON {token, tipo:29, movimiento}; también he validado la respuesta de éxito y el comportamiento del valor elegido para <code>realizarCommit</code>.</label>
            <p class="description"><strong>Atención:</strong> el manual SAG SOAP público documenta tipo 28 con XML; el contrato REST tipo 29 aún debe confirmarse con tu Swagger.</p>
          </td></tr>
          <tr><th scope="row">Envío real</th><td>
            <label><input type="checkbox" name="pya_sag15[enabled]" value="1" <?php checked( $s['enabled'], 'yes' ); ?>> Habilitar envíos automáticos de facturas reales al cambiar el pedido al estado elegido.</label>
            <p class="description">Por defecto está desactivado; el plugin no ejecuta una petición real al previsualizar.</p>
          </td></tr>
        </table>
        <?php submit_button( 'Guardar configuración SAG' ); ?>
      </form>
      <?php if ( $s['token'] ) : ?>
        <?php // Formulario separado: el botón en la tabla lo envía mediante el atributo HTML "form". ?>
        <form id="pya-sag-reveal-token-form" action="<?php echo esc_url( add_query_arg( 'page', 'pya-sag15', admin_url( 'admin.php' ) ) ); ?>" method="post" autocomplete="off">
          <?php wp_nonce_field( 'pya_sag15_reveal_token', 'pya_sag15_reveal_nonce' ); ?>
        </form>
      <?php endif; ?>
      <hr>
      <h2>Previsualizar JSON de un pedido (sin enviarlo)</h2>
      <p>Indica un ID de pedido de WooCommerce para comprobar cantidades, precios, descuentos y observaciones con unidades por variación antes de habilitar el POST. El token siempre aparece oculto.</p>
      <form action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" method="get">
        <input type="hidden" name="page" value="pya-sag15">
        <?php wp_nonce_field( 'pya_sag15_preview', 'pya_sag15_preview_nonce' ); ?>
        <label for="pya_sag15_order">ID interno del pedido: </label>
        <?php
        $sag_preview_nonce = isset( $_GET['pya_sag15_preview_nonce'] )
            ? sanitize_text_field( wp_unslash( $_GET['pya_sag15_preview_nonce'] ) ) : '';
        $sag_preview_valid = '' !== $sag_preview_nonce && (bool) wp_verify_nonce( $sag_preview_nonce, 'pya_sag15_preview' );
        $sag_preview_id = $sag_preview_valid && isset( $_GET['pya_sag15_preview_order'] )
            ? absint( wp_unslash( $_GET['pya_sag15_preview_order'] ) ) : 0;
        ?>
        <input type="number" min="1" required name="pya_sag15_preview_order" id="pya_sag15_order" value="<?php echo $sag_preview_id ? esc_attr( (string) $sag_preview_id ) : ''; ?>">
        <?php submit_button( 'Previsualizar JSON', 'secondary', 'submit', false ); ?>
      </form>
      <?php
      if ( $sag_preview_id ) {
          $order = function_exists( 'wc_get_order' ) ? wc_get_order( $sag_preview_id ) : false;
          if ( ! $order ) {
              echo '<div class="notice notice-error"><p>No existe ese pedido.</p></div>';
          } else {
              $movement = pya_sag15_build_movement( $order );
              if ( is_wp_error( $movement ) ) {
                  echo '<div class="notice notice-error"><p>' . esc_html( $movement->get_error_message() ) . '</p></div>';
                  echo '<h3>Atributos de las variaciones del pedido (diagnóstico, sin envío)</h3>';
                  echo '<table class="widefat striped" style="max-width:900px"><thead><tr><th>Producto</th><th>Atributos seleccionados</th><th>Unidades SAG detectadas</th></tr></thead><tbody>';
                  foreach ( $order->get_items( 'line_item' ) as $line ) {
                      if ( ! $line instanceof WC_Order_Item_Product ) { continue; }
                      $product = $line->get_product();
                      $attrs = $product instanceof WC_Product_Variation ? $product->get_variation_attributes( false ) : array();
                      $list = array();
                      foreach ( $attrs as $k => $v ) {
                          $list[] = sanitize_text_field( (string) $k ) . ' = ' . sanitize_text_field( (string) $v );
                      }
                      echo '<tr><td>' . esc_html( $line->get_name() ) . '</td><td>' . esc_html( implode( '; ', $list ) ) . '</td><td>' . esc_html( (string) pya_sag15_units( $line ) ) . '</td></tr>';
                  }
                  echo '</tbody></table>';
              } else {
                  $preview = pya_sag15_build_request( $movement, '[TOKEN_OCULTO]' );
                  $json = wp_json_encode( $preview, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
                  echo '<p><strong>Solo previsualización. No se realizó ninguna solicitud a SAG.</strong></p>';
                  echo '<h3>Cómo se identificaron las unidades de cada producto</h3>';
                  echo '<table class="widefat striped" style="max-width:900px"><thead><tr><th>Producto</th><th>Atributo detectado</th><th>Unidades por presentación</th><th>Unidades comerciales compradas</th></tr></thead><tbody>';
                  foreach ( $order->get_items( 'line_item' ) as $line ) {
                      if ( ! $line instanceof WC_Order_Item_Product ) { continue; }
                      $factor = pya_sag15_units( $line );
                      $autodata = sag_erp_auto_detect_variation_units( $line );
                      $stored_attribute = (string) $line->get_meta( '_sag_erp_units_attribute', true );
                      $label = ! $line->get_variation_id() ? 'Producto simple (1 unidad)' : ( $stored_attribute ? $stored_attribute : ( is_array( $autodata ) && $factor === $autodata['units'] ? $autodata['attribute'] : 'Configuración o metadato de la variación' ) );
                      echo '<tr><td>' . esc_html( $line->get_name() ) . '</td><td>' . esc_html( $label ) . '</td><td>' . esc_html( (string) $factor ) . '</td><td>' . esc_html( (string) $line->get_quantity() ) . '</td></tr>';
                  }
                  echo '</tbody></table>';
                  echo '<pre style="max-height:650px;overflow:auto;background:#fff;border:1px solid #ccc;padding:14px">' . esc_html( $json ) . '</pre>';
              }
          }
      }
      ?>
      <?php pya_sag15_diagnostic_panel( $s ); ?>
      <p>Logs: <strong>WooCommerce → Estado → Registros</strong>, fuente <code>integracion-erp-sag</code>.</p>
    </div>
    <?php
}

/**
 * Unidades físicas de SAG: metadato opcional por variación, independiente del
 * nombre de atributos comerciales del catálogo.
 */
function sag_erp_units_factor( $raw ) {
    if ( ! is_scalar( $raw ) ) {
        return null;
    }
    $value = trim( (string) $raw );
    if ( ! preg_match( '/^[1-9][0-9]{0,7}$/D', $value ) ) {
        return null;
    }
    $number = (int) $value;
    return $number > 0 && $number <= 100000000 ? $number : null;
}

function sag_erp_variation_units_field( $loop, $variation_data, $variation ) {
    if ( ! function_exists( 'woocommerce_wp_text_input' ) || ! isset( $variation->ID ) ) {
        return;
    }
    woocommerce_wp_text_input( array(
        'id'                => 'sag_erp_units_factor_' . absint( $loop ),
        'name'              => 'sag_erp_units_factor[' . absint( $loop ) . ']',
        'label'             => 'Unidades SAG por presentación',
        'description'       => 'Opcional: cantidad física que representa UNA unidad vendida de esta variación. Ej.: 500. Si queda vacío, se realiza la detección automática, conservando configuraciones anteriores.',
        'desc_tip'          => true,
        'value'             => (string) get_post_meta( absint( $variation->ID ), '_sag_erp_units_factor', true ),
        'type'              => 'number',
        'custom_attributes' => array( 'min' => '1', 'max' => '100000000', 'step' => '1' ),
        'wrapper_class'     => 'form-row form-row-full',
    ) );
}
add_action( 'woocommerce_variation_options_pricing', 'sag_erp_variation_units_field', 10, 3 );

function sag_erp_save_variation_units( $variation_id, $index ) {
    // WooCommerce valida el nonce antes de invocar woocommerce_save_product_variation;
    // verificar el nonce aquí de nuevo rompería las actualizaciones AJAX de variaciones.
    if ( ! current_user_can( 'edit_post', $variation_id ) ) {
        return;
    }
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- El hook WooCommerce ya verificó el nonce de la operación.
    if ( ! isset( $_POST['sag_erp_units_factor'] ) || ! is_array( $_POST['sag_erp_units_factor'] ) ) {
        return;
    }
    // El hook de WooCommerce se ejecuta después de validar el nonce de guardado del producto.
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verificación de nonce realizada por WooCommerce antes del hook.
    $fields = map_deep( wp_unslash( $_POST['sag_erp_units_factor'] ), 'sanitize_text_field' );
    if ( ! array_key_exists( $index, $fields ) || ! is_scalar( $fields[ $index ] ) ) {
        return;
    }
    $raw = trim( (string) $fields[ $index ] );
    if ( '' === $raw ) {
        delete_post_meta( absint( $variation_id ), '_sag_erp_units_factor' );
        return;
    }
    $units = sag_erp_units_factor( $raw );
    if ( null !== $units ) {
        update_post_meta( absint( $variation_id ), '_sag_erp_units_factor', $units );
    }
}
add_action( 'woocommerce_save_product_variation', 'sag_erp_save_variation_units', 10, 2 );

/** Conserva el factor histórico del producto vendido aunque cambie el catálogo. */
function sag_erp_snapshot_variation_units( $item, $product ) {
    if ( ! $item instanceof WC_Order_Item_Product || ! $product instanceof WC_Product_Variation ) {
        return;
    }
    if ( '' !== (string) $item->get_meta( '_sag_erp_units_factor', true ) ) {
        return;
    }
    $units = sag_erp_units_factor( $product->get_meta( '_sag_erp_units_factor', true ) );
    if ( null !== $units ) {
        $item->update_meta_data( '_sag_erp_units_factor', $units );
        return;
    }
    // Guarda la unidad descubierta en la línea al comprar, para que un cambio
    // posterior del catálogo no altere las facturas de pedidos históricos.
    $detected_units = pya_sag15_units( $item );
    if ( null !== $detected_units ) {
        $item->update_meta_data( '_sag_erp_units_factor', $detected_units );
        $auto = sag_erp_auto_detect_variation_units( $item );
        if ( is_array( $auto ) && (int) $auto['units'] === (int) $detected_units ) {
            $item->update_meta_data( '_sag_erp_units_attribute', sanitize_text_field( $auto['attribute'] ) );
        }
    }
}

/** Guarda el precio normal de la PRESENTACIÓN en el momento de comprar, antes de impuestos. */
function pya_sag15_snapshot_regular( $item, $product ) {
    if ( ! $item instanceof WC_Order_Item_Product || ! $product instanceof WC_Product ) {
        return;
    }
    if ( '' !== (string) $item->get_meta( '_pya_sag15_regular_unit_ex_tax', true ) ) {
        return;
    }
    $regular = $product->get_regular_price();
    if ( '' === $regular || ! is_numeric( $regular ) ) {
        return;
    }
    $price = wc_get_price_excluding_tax( $product, array( 'price' => (float) $regular, 'qty' => 1 ) );
    if ( '' !== (string) $price && is_numeric( $price ) ) {
        $item->update_meta_data( '_pya_sag15_regular_unit_ex_tax', wc_format_decimal( $price, 6 ) );
    }
}
add_action( 'woocommerce_checkout_create_order_line_item', function ( $item, $key, $cart_values, $order ) {
    $product = isset( $cart_values['data'] ) ? $cart_values['data'] : false;
    pya_sag15_snapshot_regular( $item, $product );
    sag_erp_snapshot_variation_units( $item, $product );
}, 10, 4 );

// Cobertura adicional para Store API / Checkout Blocks si el checkout usa ese gancho.
add_action( 'woocommerce_store_api_checkout_update_order_from_request', function ( $order, $request ) {
    if ( ! $order instanceof WC_Order ) {
        return;
    }
    foreach ( $order->get_items( 'line_item' ) as $item ) {
        if ( $item instanceof WC_Order_Item_Product && $item->get_product() ) {
            pya_sag15_snapshot_regular( $item, $item->get_product() );
            sag_erp_snapshot_variation_units( $item, $item->get_product() );
            $item->save();
        }
    }
}, 10, 2 );

/**
 * Interpreta unidades enteras, con miles o con sufijos inequívocos.
 * No interpreta decimales, años, medidas ni cadenas numéricas arbitrarias.
 */
function sag_erp_parse_variation_quantity( $raw ) {
    if ( ! is_scalar( $raw ) ) {
        return null;
    }
    $value = trim( (string) $raw );
    $value = preg_replace( '/\s+/u', ' ', $value );
    // Ejemplos: 500, 1.000, 1,000, 500 facturas, caja de 50, pack x 100.
    if ( ! preg_match( '/^(?:(?:caja|paquete|pack|rollo|resma|bolsa|sobre)\s*(?:de|x|×)?\s*|x\s*)?((?:[0-9]{1,3}(?:[.,][0-9]{3})+)|(?:[0-9]{1,8}))\s*(?:(?:unidades?|unds?|uds?|piezas?|hojas?|facturas?|etiquetas?|copias?|impresiones?))?$/iu', $value, $m ) ) {
        return null;
    }
    return sag_erp_units_factor( str_replace( array( '.', ',' ), '', $m[1] ) );
}

/** Clasificación conservadora del nombre del atributo (no de su valor). */
function sag_erp_attribute_unit_role( $attribute_name ) {
    $name = strtolower( sanitize_title( (string) $attribute_name ) );
    $name = str_replace( '_', '-', preg_replace( '/^(?:attribute-)?pa[-_]/', '', $name ) );
    // Valores como talla 42, calibre 20 o largo 50 no son cantidades de unidades.
    if ( preg_match( '/(?:^|-)(?:color|colores|talla|tallas|size|tamano|tamanos|calibre|gramaje|peso|alto|altura|ancho|largo|longitud|diametro|modelo|referencia|version|ano|year|voltaje|potencia|capacidad|edad|temperatura|medida|dimension|dimensiones|cm|mm|kg|litro|litros|grosor)(?:-|$)/', $name ) ) {
        return 'excluded';
    }
    if ( preg_match( '/(?:^|-)(?:cantidad|cantidades|unidades|unidad|unid|facturas|etiquetas|hojas|piezas|copias|impresiones|presentacion|presentaciones|paquete|paquetes|contenido|empaque)(?:-|$)/', $name ) ) {
        return 'named';
    }
    return 'other';
}

/**
 * Identifica en el pedido la elección de atributos y, sólo como respaldo, en el catálogo.
 * No recorre el catálogo: consulta únicamente la variación de la línea actual.
 */
function sag_erp_auto_detect_variation_units( $item, $settings = null ) {
    $settings = is_array( $settings ) ? $settings : pya_sag15_settings();
    $mode = isset( $settings['auto_units_mode'] ) ? $settings['auto_units_mode'] : 'unique';
    if ( 'off' === $mode || ! $item instanceof WC_Order_Item_Product || ! $item->get_variation_id() ) {
        return null;
    }
    $variation = $item->get_product();
    if ( ! $variation instanceof WC_Product_Variation ) {
        $variation = wc_get_product( $item->get_variation_id() );
    }
    if ( ! $variation instanceof WC_Product_Variation ) {
        return null;
    }
    $attributes = $variation->get_variation_attributes( false );
    if ( ! is_array( $attributes ) ) {
        return null;
    }
    $named = array();
    $generic = array();
    $excluded_numeric = 0;
    foreach ( $attributes as $attribute_key => $current_value ) {
        $key = preg_replace( '/^attribute_/', '', (string) $attribute_key );
        $role = sag_erp_attribute_unit_role( $key );
        $raw = null;
        // Los metadatos históricos de la línea tienen prioridad sobre el catálogo actual.
        foreach ( array( $key, 'attribute_' . $key ) as $meta_key ) {
            $order_value = $item->get_meta( $meta_key, true );
            if ( is_scalar( $order_value ) && '' !== trim( (string) $order_value ) ) {
                $raw = $order_value;
                break;
            }
        }
        if ( null === $raw && is_scalar( $current_value ) ) {
            $raw = $current_value;
        }
        // Para términos de atributos globales, la variación puede guardar el slug.
        $value_text = $raw;
        if ( is_scalar( $raw ) && taxonomy_exists( $key ) ) {
            $term = get_term_by( 'slug', (string) $raw, $key );
            if ( $term && ! is_wp_error( $term ) ) {
                $value_text = $term->name;
            }
        }
        $units = sag_erp_parse_variation_quantity( $value_text );
        if ( null === $units && $value_text !== $raw ) {
            $units = sag_erp_parse_variation_quantity( $raw );
        }
        if ( null === $units ) {
            continue;
        }
        if ( 'excluded' === $role ) {
            $excluded_numeric++;
            continue;
        }
        $entry = array( 'units' => $units, 'attribute' => $key, 'value' => (string) $value_text );
        if ( 'named' === $role ) {
            $named[] = $entry;
        } else {
            $generic[] = $entry;
        }
    }
    // Los atributos semánticos prevalecen sobre propiedades numéricas no relacionadas.
    // Si se detectan dos candidatos prioritarios, por seguridad no se elige uno.
    if ( 1 === count( $named ) ) {
        return $named[0];
    }
    if ( count( $named ) > 1 ) {
        return null;
    }
    // En el modo amplio sólo se acepta un atributo numérico entre las opciones de la variación.
    if ( 'unique' === $mode && 1 === count( $generic ) && 0 === $excluded_numeric ) {
        return $generic[0];
    }
    return null;
}

/** Extrae las unidades por presentación; no confunde la variación con unidades del carrito. */
function pya_sag15_units( $item ) {
    if ( ! $item->get_variation_id() ) {
        return 1;
    }
    // Prioridad 1: snapshot del pedido (si fue guardado al comprar).
    $saved_units = sag_erp_units_factor( $item->get_meta( '_sag_erp_units_factor', true ) );
    if ( null !== $saved_units ) {
        return $saved_units;
    }
    // Prioridad 2: metadato específico de la variación actual.
    $variation = $item->get_product();
    if ( $variation instanceof WC_Product_Variation ) {
        $saved_units = sag_erp_units_factor( $variation->get_meta( '_sag_erp_units_factor', true ) );
        if ( null !== $saved_units ) {
            return $saved_units;
        }
    }
    // Prioridad 3: atributo(s) que expresan unidades, configurados por empresa.
    // Se revisan en el pedido y en la variación actual, también para pedidos antiguos.
    $slugs = sag_erp_unit_attribute_slugs( pya_sag15_settings() );
    $found_units = array();
    $product = $item->get_product();
    foreach ( $slugs as $bare ) {
        $keys = array_unique( array( $bare, 'pa_' . $bare, 'attribute_' . $bare, 'attribute_pa_' . $bare ) );
        $values = array();
        foreach ( $keys as $key ) {
            $raw = $item->get_meta( $key, true );
            if ( is_scalar( $raw ) && '' !== trim( (string) $raw ) ) {
                $values[] = (string) $raw;
            }
        }
        if ( $product instanceof WC_Product_Variation ) {
            $attributes = $product->get_attributes();
            foreach ( array( $bare, 'pa_' . $bare ) as $key ) {
                if ( isset( $attributes[ $key ] ) ) {
                    $values[] = (string) $attributes[ $key ];
                }
                $text = $product->get_attribute( $key );
                if ( $text ) {
                    $values[] = (string) $text;
                }
            }
        }
        // Un atributo global puede guardar el slug del término en lugar de su nombre visible.
        if ( taxonomy_exists( 'pa_' . $bare ) ) {
            $original_values = $values;
            foreach ( $original_values as $value ) {
                $term = get_term_by( 'slug', sanitize_title( $value ), 'pa_' . $bare );
                if ( $term && ! is_wp_error( $term ) ) {
                    $values[] = (string) $term->name;
                }
            }
        }
        foreach ( $values as $value ) {
            if ( preg_match( '/^\s*(?:paquete\s*(?:de|x|×)?\s*|caja\s*(?:de|x|×)?\s*|x\s*)?(\d+)\s*(?:[-\s]*(?:unidades|unidad|unds|und|uds|ud))?\s*$/iu', trim( $value ), $m ) ) {
                $n = (int) $m[1];
                if ( $n > 0 && $n <= 100000000 ) {
                    $found_units[ $n ] = $n;
                }
            }
        }
    }
    // Si dos atributos distintos proporcionan unidades incompatibles, no inventamos una cantidad.
    if ( 1 === count( $found_units ) ) {
        return (int) reset( $found_units );
    }
    // Si hubo conflicto entre atributos prioritarios, nunca se adivina.
    if ( count( $found_units ) > 1 ) {
        return null;
    }
    // Prioridad 4: inspección de la variación de ESTE ítem, sin listas de productos.
    $auto = sag_erp_auto_detect_variation_units( $item );
    return is_array( $auto ) ? (int) $auto['units'] : null;
}

/** Lee el precio regular de la compra; último recurso: catálogo ACTUAL. */
function pya_sag15_regular_price( $item, $product ) {
    foreach ( array( '_pya_sag15_regular_unit_ex_tax', '_erp_sag_precio_normal_presentacion' ) as $key ) {
        $snapshot = $item->get_meta( $key, true );
        if ( '' !== (string) $snapshot && is_numeric( $snapshot ) ) {
            return (float) $snapshot;
        }
    }
    if ( ! $product ) {
        return new WP_Error( 'pya_sag_sin_producto', 'No hay producto ni precio normal histórico para el ítem ' . $item->get_id() );
    }
    $regular = $product->get_regular_price();
    if ( '' === $regular || ! is_numeric( $regular ) ) {
        return new WP_Error( 'pya_sag_sin_precio', 'No hay precio regular para el ítem ' . $item->get_id() );
    }
    $price = wc_get_price_excluding_tax( $product, array( 'price' => (float) $regular, 'qty' => 1 ) );
    if ( '' === (string) $price || ! is_numeric( $price ) ) {
        return new WP_Error( 'pya_sag_precio_no_numerico', 'Precio regular no numérico en línea ' . $item->get_id() );
    }
    return (float) $price;
}

/**
 * Descripción legible de una línea, sin depender del SKU ni del nombre del
 * atributo. Usa el nombre HISTÓRICO conservado en el pedido.
 * No modifica cantidades ni precios del movimientoDetalle de SAG.
 */
function sag_erp_observation_product( $item, $qty, $units, $sku ) {
    $nombre = sanitize_text_field( wp_strip_all_tags( (string) $item->get_name() ) );
    if ( '' === trim( $nombre ) ) {
        $nombre = sanitize_text_field( (string) $sku );
    }
    if ( $item->get_variation_id() ) {
        // En una variación se muestra el contenido del paquete, no su SKU.
        $cantidad_variacion = number_format_i18n( $units, 0 );
        if ( $qty > 1 ) {
            return number_format_i18n( $qty, 0 ) . ' x ' . $cantidad_variacion . ' ' . $nombre;
        }
        return $cantidad_variacion . ' ' . $nombre;
    }
    // Los productos simples representan una unidad física por ítem comprado.
    return number_format_i18n( $qty, 0 ) . ' ' . $nombre;
}

/**
 * Cada unidad comercial comprada genera UN detalle SAG.
 * Ejemplo 2 paquetes de 50: dos detalles de cantidad=50, no un detalle de 100.
 */
function pya_sag15_build_movement( $order ) {
    // Fecha ORIGINAL del pedido (en la zona horaria local de WooCommerce),
    // nunca la fecha en que se previsualiza o se transmite al ERP.
    $created_at = $order->get_date_created();
    if ( ! $created_at ) {
        return new WP_Error( 'pya_sag_sin_fecha', 'No se encontró la fecha de creación del pedido.' );
    }
    $fecha_documento = $created_at->date( 'Y-m-d' );

    if ( 'COP' !== $order->get_currency() ) {
        return new WP_Error( 'pya_sag_moneda', 'Este documento usa ' . $order->get_currency() . ', pero esta versión integra pedidos WooCommerce en COP. Cambiar Moneda SAG no convierte divisas.' );
    }
    $s = pya_sag15_settings();
    $nit = trim( (string) $order->get_meta( $s['nit_meta'], true ) );
    if ( '' === $nit ) {
        $alternate = '_' === substr( $s['nit_meta'], 0, 1 ) ? substr( $s['nit_meta'], 1 ) : '_' . $s['nit_meta'];
        $nit = trim( (string) $order->get_meta( $alternate, true ) );
    }
    if ( '' === $nit ) {
        return new WP_Error( 'pya_sag_sin_nit', 'No se encontró NIT. Revisa la clave de metadatos del pedido.' );
    }
    $details = array();
    $detail_id = 0;
    $observaciones_variaciones = array();
    $observaciones_items = array();
    $observaciones_productos = array();
    $total_unidades_sag = 0;
    $total_items = 0;
    foreach ( $order->get_items( 'line_item' ) as $item ) {
        if ( ! $item instanceof WC_Order_Item_Product ) {
            continue;
        }
        $raw_qty = (float) $item->get_quantity();
        if ( $raw_qty <= 0 || $raw_qty !== (float) (int) $raw_qty ) {
            return new WP_Error( 'pya_sag_qty', 'La línea ' . $item->get_id() . ' contiene una cantidad comercial no entera.' );
        }
        $qty = (int) $raw_qty;
        if ( $qty > PYA_SAG15_MAX_DETALLES - $detail_id ) {
            return new WP_Error( 'pya_sag_limite', 'El pedido supera los ' . PYA_SAG15_MAX_DETALLES . ' detalles permitidos por seguridad.' );
        }
        $units = pya_sag15_units( $item );
        if ( null === $units ) {
            $variation_product = $item->get_product();
            $attribute_names = $variation_product instanceof WC_Product_Variation
                ? array_keys( $variation_product->get_variation_attributes( false ) ) : array();
            $attribute_names = array_map( 'sanitize_text_field', array_slice( $attribute_names, 0, 12 ) );
            return new WP_Error( 'pya_sag_unidades', 'No se reconoce una cantidad única en la línea ' . $item->get_id()
                . ( $attribute_names ? '. Atributos de la variación: ' . implode( ', ', $attribute_names ) : '' )
                . '. Revisa la previsualización, los nombres de atributos o define un factor SAG en esa variación.' );
        }
        $product = $item->get_product();
        $sku = $product ? trim( (string) $product->get_sku() ) : '';
        if ( '' === $sku ) {
            $parent = wc_get_product( $item->get_product_id() );
            $sku = $parent ? trim( (string) $parent->get_sku() ) : '';
        }
        if ( '' === $sku ) {
            return new WP_Error( 'pya_sag_sku', 'Falta SKU de SAG en la línea ' . $item->get_id() );
        }
        $total_items += $qty;
        $total_unidades_sag += $qty * $units;
        $observaciones_productos[] = sag_erp_observation_product( $item, $qty, $units, $sku );
        $observaciones_items[] = sprintf('%s: %d x %d = %d unidades',
            sanitize_text_field( $sku ), $qty, $units, $qty * $units
        );
        // Sólo los productos variables agregan un resumen a las observaciones.
        // $qty representa paquetes comprados; $units es el contenido de cada paquete.
        // Mantener una entrada por línea facilita conciliar lo observado con los detalles SAG.
        if ( $item->get_variation_id() ) {
            $observaciones_variaciones[] = sprintf(
                '%s: %d x %d = %d unidades',
                sanitize_text_field( $sku ),
                $qty,
                $units,
                $qty * $units
            );
        }
        $regular = pya_sag15_regular_price( $item, $product );
        if ( is_wp_error( $regular ) ) {
            return $regular;
        }
        $regular_total = $regular * $qty;
        $subtotal = (float) $item->get_subtotal(); // Sin IVA, después de rebaja, antes de cupón.
        $total = (float) $item->get_total();       // Sin IVA, después de cupón.
        if ( $subtotal < 0 || $total < 0 || $total > $subtotal + 0.02 || $subtotal > $regular_total + 0.02 ) {
            return new WP_Error( 'pya_sag_totales', 'No concilian precio normal, subtotal y total de la línea ' . $item->get_id() );
        }
        if ( $regular_total <= 0 && $subtotal > 0 ) {
            return new WP_Error( 'pya_sag_regular_cero', 'Precio normal cero e importe positivo en la línea ' . $item->get_id() );
        }

        // Ambos campos SAG son PORCENTAJES y el segundo es secuencial al primero.
        // REBAJA (regular -> precio con oferta) y CUPÓN (subtotal -> total).
        $discount_sale = $regular_total > 0 ? 100 * ( $regular_total - $subtotal ) / $regular_total : 0;
        $discount_coupon = $subtotal > 0 ? 100 * ( $subtotal - $total ) / $subtotal : 0;
        $discount_sale = min( 100, max( 0, $discount_sale ) );
        $discount_coupon = min( 100, max( 0, $discount_coupon ) );
        // Impuestos del pedido, no los del catálogo actual.
        $subtotal_tax = (float) $item->get_subtotal_tax();
        $tax_pct = $subtotal > 0 ? ( 100 * $subtotal_tax / $subtotal ) : 0;
        if ( $tax_pct < 0 || $tax_pct > 100 ) {
            return new WP_Error( 'pya_sag_impuesto', 'Impuesto fuera de rango en la línea ' . $item->get_id() );
        }
        $regular_per_physical_unit = $regular / $units;
        for ( $i = 0; $i < $qty; $i++ ) {
            $detail_id++;
            $details[] = array(
                'movimientoId'        => (int) $s['movimientoId'],
                'movimientoDetalleId' => $detail_id,
                'codigoArticulo'      => $sku,
                'cantidad'            => $units,
                'valorUnitario'       => round( $regular_per_physical_unit, 6 ),
                'descuento'           => round( $discount_sale, 6 ),
                'descuento2'          => round( $discount_coupon, 6 ),
                'iva'                 => round( $tax_pct, 6 ),
                'bodega'              => (string) $s['bodega'],
            );
        }
    }
    if ( 0 === $detail_id ) {
        return new WP_Error( 'pya_sag_vacio', 'Este pedido no tiene artículos de producto.' );
    }
    // Observaciones personalizadas por empresa; sustitución plana sin evaluar código.
    $resumen_variaciones = ! empty( $observaciones_variaciones )
        ? ' Cantidades por variación: ' . implode( '; ', $observaciones_variaciones ) . '.'
        : '';
    $tokens = array(
        '{pedido}'              => (string) $order->get_order_number(),
        '{fecha_pedido}'        => $fecha_documento,
        '{variaciones}'         => implode( '; ', $observaciones_variaciones ),
        '{resumen_variaciones}' => $resumen_variaciones,
        '{productos_variacion}' => implode( '; ', $observaciones_productos ),
        '{items}'               => implode( '; ', $observaciones_items ),
        '{cantidad_total}'      => (string) $total_unidades_sag,
        '{cantidad_items}'      => (string) $total_items,
    );
    $observaciones = sanitize_textarea_field( strtr( (string) $s['observations_tpl'], $tokens ) );
    // No envía observaciones demasiado extensas a SAG sin validar el contrato REST.
    if ( strlen( $observaciones ) > 3500 ) {
        return new WP_Error( 'sag_observaciones_extensas', 'Las observaciones superan 3500 caracteres; simplifica la plantilla o el resumen de productos.' );
    }
    // Encabezado construido íntegramente con los parámetros de esta empresa,
    // salvo datos que siempre vienen del pedido (NIT, fecha, ítems, observaciones).
    return array_merge( pya_sag15_header_movement_values( $s ), array(
        'nit'               => $nit,
        'fechaDocumento'    => $fecha_documento,
        'observaciones'     => $observaciones,
        'movimientoDetalle' => $details,
    ) );
}

// ADAPTADOR del contrato REST. El envoltorio JSON de Swagger está POR VERIFICAR.
function pya_sag15_build_request( $movement, $token ) {
    return array( 'token' => $token, 'tipo' => 29, 'movimiento' => $movement );
}

function pya_sag15_response_success( $body ) {
    $json = json_decode( $body, true );
    if ( is_string( $json ) ) {
        $json = json_decode( $json, true );
    }
    return pya_sag15_has_explicit_success( $json );
}
function pya_sag15_has_explicit_success( $json ) {
    if ( ! is_array( $json ) ) {
        return false;
    }
    // Si hay un campo de error explícito, no confundir un 'success' interno.
    foreach ( $json as $key => $value ) {
        if ( ! is_string( $key ) ) {
            continue;
        }
        if ( in_array( strtolower( $key ), array( 'estado', 's_estado', 'status', 'success', 'exito' ), true ) ) {
            $str = is_scalar( $value ) ? strtoupper( trim( (string) $value ) ) : '';
            return in_array( $str, array( 'OK', 'SUCCESS', 'EXITOSO', 'TRUE', '1', 'S' ), true );
        }
    }
    foreach ( $json as $value ) {
        if ( is_array( $value ) && pya_sag15_has_explicit_success( $value ) ) {
            return true;
        }
    }
    return false;
}

/**
 * Resumen DEPURADO de la respuesta SAG. No se guarda el cuerpo bruto ni la
 * solicitud (que contiene token y datos de facturación). Se limita el tamaño
 * para evitar respuestas enormes y datos personales innecesarios.
 */
function sag_erp_redact_response_text( $raw, $token = '', $limit = 500 ) {
    if ( ! is_scalar( $raw ) ) {
        return '';
    }
    $text = sanitize_text_field( wp_strip_all_tags( (string) $raw ) );
    if ( '' !== (string) $token ) {
        $text = str_ireplace( (string) $token, '[CREDENCIAL_OCULTA]', $text );
    }
    $text = preg_replace( '/\b(?:Bearer)\s+[A-Za-z0-9._~-]+/i', 'Bearer [OCULTO]', $text );
    $text = preg_replace( '/\b(token|password|passwd|authorization|api[_-]?key|secret|clave)\s*[:=]\s*[^,;\s]+/iu', '$1=[OCULTO]', $text );
    $text = preg_replace( '/\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/i', '[CREDENCIAL_OCULTA]', $text );
    $text = preg_replace( '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[EMAIL_OCULTO]', $text );
    $text = preg_replace( '/\b(?:NIT|c[eé]dula|documento(?:\s+de\s+identidad)?)\s*[:=#-]?\s*\d[\d.\-]{5,}\b/iu', 'Documento [OCULTO]', $text );
    $text = preg_replace( '/\b\d{9,}\b/', '[NUMERO_OCULTO]', $text );
    return substr( trim( (string) $text ), 0, max( 0, (int) $limit ) );
}

/** Extrae únicamente campos de resultado/mensaje; ignora campos de datos personales. */
function sag_erp_collect_response_fields( $node, &$collected, $token, $depth = 0 ) {
    if ( ! is_array( $node ) || $depth > 6 || count( $collected ) >= 12 ) {
        return;
    }
    $allowed = array( 'message', 'mensaje', 's_mensaje', 'error', 'errors', 'error_description', 'detail', 'details', 'description', 'descripcion', 'title', 'status', 'estado', 's_estado', 'success', 'exito', 'code', 'codigo', 'type' );
    foreach ( $node as $key => $value ) {
        if ( count( $collected ) >= 12 ) {
            break;
        }
        $label = is_string( $key ) ? strtolower( trim( $key ) ) : '';
        // Los campos con credenciales, datos de pedido y payload no se almacenan.
        if ( '' !== $label && preg_match( '/token|secret|clave|password|authorization|api.?key|nit|tercero|cliente|email|pedido|factura|movimiento|documento|articulo|body|request/i', $label ) ) {
            continue;
        }
        if ( is_scalar( $value ) && in_array( $label, $allowed, true ) ) {
            $clean = sag_erp_redact_response_text( $value, $token, 360 );
            if ( '' !== $clean ) {
                $collected[] = $label . ': ' . $clean;
            }
        } elseif ( is_array( $value ) ) {
            if ( in_array( $label, $allowed, true ) && isset( $value[0] ) && is_scalar( $value[0] ) ) {
                foreach ( array_slice( $value, 0, 3 ) as $entry ) {
                    $clean = sag_erp_redact_response_text( $entry, $token, 360 );
                    if ( '' !== $clean ) { $collected[] = $label . ': ' . $clean; }
                }
            }
            // La respuesta puede envolver los errores dentro de objetos anidados.
            sag_erp_collect_response_fields( $value, $collected, $token, $depth + 1 );
        }
    }
}

/** Identifica señales explícitas de rechazo sin afirmar que SAG no haya grabado nada. */
function sag_erp_response_explicit_failure( $value, $depth = 0 ) {
    if ( ! is_array( $value ) || $depth > 6 ) {
        return false;
    }
    foreach ( $value as $key => $entry ) {
        $label = is_string( $key ) ? strtolower( trim( $key ) ) : '';
        if ( in_array( $label, array( 'success', 'exito', 's_estado', 'estado', 'status' ), true ) && is_scalar( $entry ) ) {
            if ( false === $entry ) { return true; }
            $status = strtoupper( trim( (string) $entry ) );
            if ( in_array( $status, array( 'FALSE', '0', 'N', 'NO', 'ERROR', 'FAIL', 'FAILED', 'RECHAZADO', 'REJECTED', 'INVALID', 'NOK' ), true ) ) {
                return true;
            }
        }
        if ( in_array( $label, array( 'error', 'errors' ), true ) && ! empty( $entry ) && $entry !== false && strtolower( trim( (string) ( is_scalar( $entry ) ? $entry : 'x' ) ) ) !== 'false' && $entry !== '0' ) {
            return true;
        }
        if ( is_array( $entry ) && sag_erp_response_explicit_failure( $entry, $depth + 1 ) ) {
            return true;
        }
    }
    return false;
}

/** No realiza ninguna petición; interpreta la respuesta ya recibida. */
function sag_erp_describe_http_result( $response, $token ) {
    $when = current_time( 'mysql' );
    if ( is_wp_error( $response ) ) {
        return array(
            'when' => $when,
            'http' => 0,
            'result' => 'sin_confirmacion',
            'message' => sag_erp_redact_response_text( $response->get_error_message(), $token, 500 ),
            'details' => 'Error de transporte: ' . sag_erp_redact_response_text( $response->get_error_code(), $token, 80 ),
        );
    }
    $http = (int) wp_remote_retrieve_response_code( $response );
    $body = (string) wp_remote_retrieve_body( $response );
    $body_limited = substr( $body, 0, 32768 );
    $decoded = json_decode( $body_limited, true );
    if ( is_string( $decoded ) ) {
        $second = json_decode( $decoded, true );
        if ( JSON_ERROR_NONE === json_last_error() ) { $decoded = $second; }
    }
    $messages = array();
    if ( is_array( $decoded ) ) {
        sag_erp_collect_response_fields( $decoded, $messages, $token );
    } elseif ( is_string( $decoded ) ) {
        $messages[] = sag_erp_redact_response_text( $decoded, $token, 450 );
    } elseif ( '' !== trim( $body_limited ) ) {
        $messages[] = sag_erp_redact_response_text( $body_limited, $token, 450 );
    }
    $messages = array_values( array_unique( array_filter( $messages ) ) );
    $details = substr( implode( ' | ', $messages ), 0, 1800 );
    $message = $messages ? preg_replace( '/^[a-z_]+:\s*/i', '', $messages[0] ) : '';
    $confirmed = $http >= 200 && $http < 300 && pya_sag15_response_success( $body );
    $failure = is_array( $decoded ) && sag_erp_response_explicit_failure( $decoded );
    if ( $confirmed && ! $failure ) {
        $result = 'enviado_confirmado';
    } elseif ( $failure || ( $http >= 400 && $http < 500 ) ) {
        $result = 'rechazo_reportado';
    } else {
        $result = 'sin_confirmacion';
    }
    return array(
        'when' => $when,
        'http' => $http,
        'result' => $result,
        'message' => substr( (string) $message, 0, 500 ),
        'details' => $details,
    );
}

/**
 * Auditoría visible desde WordPress y persistida en metadatos CRUD (compatible HPOS).
 * El historial sólo guarda un resumen reducido y depurado; nunca el cuerpo
 * íntegro del ERP, token, NIT ni JSON de la solicitud.
 */
function pya_sag15_audit( $order, $code, $message, $level = 'info', $private_note = false ) {
    if ( ! $order instanceof WC_Order ) {
        return;
    }
    $allowed_levels = array( 'info', 'warning', 'error' );
    $level = in_array( $level, $allowed_levels, true ) ? $level : 'info';
    $entry = array(
        'when'    => current_time( 'mysql' ),
        'code'    => sanitize_key( $code ),
        'message' => substr( sanitize_text_field( $message ), 0, 350 ),
        'level'   => $level,
    );
    $history = $order->get_meta( '_pya_sag15_diagnostic_history', true );
    $history = is_array( $history ) ? $history : array();
    $history[] = $entry;
    $history = array_slice( $history, -25 );
    $order->update_meta_data( '_pya_sag15_diagnostic_history', $history );
    $order->save();

    $recent = get_option( 'pya_sag15_diagnostic_recent', array() );
    $recent = is_array( $recent ) ? $recent : array();
    $recent[] = array_merge( array( 'order_id' => (int) $order->get_id() ), $entry );
    update_option( 'pya_sag15_diagnostic_recent', array_slice( $recent, -40 ), false );

    if ( function_exists( 'wc_get_logger' ) ) {
        wc_get_logger()->log(
            $level,
            'Pedido #' . $order->get_id() . ' [' . $entry['code'] . '] ' . $entry['message'],
            array( 'source' => 'integracion-erp-sag' )
        );
    }
    if ( $private_note ) {
        $order->add_order_note( '[Integración SAG] ' . $entry['message'], false );
    }
}

/**
 * Desde 1.6.5 no registramos cambios de estado ajenos al disparador seleccionado.
 * WooCommerce puede transicionar varias veces un pedido; no implica varios POST a SAG.
 */

/** Diagnóstico no envía facturas ni altera el estado del pedido. */
function pya_sag15_diagnostic_panel( $settings ) {
    if ( ! current_user_can( 'manage_options' ) ) {
        return;
    }
    echo '<hr><h2>Diagnóstico de eventos y envíos SAG</h2>';
    echo '<p>Esta consulta <strong>nunca llama a SAG</strong>. Muestra eventos, códigos HTTP y un resumen depurado de la última respuesta del ERP. Un cambio posterior de estado del mismo pedido no implica otro POST. Los registros comienzan en la versión 1.6.3; no se pueden reconstruir eventos anteriores.</p>';
    $ready = 'yes' === $settings['enabled']
        && 'yes' === $settings['contract_confirmed']
        && 'S' === $settings['realizarCommit']
        && pya_sag15_valid_endpoint( $settings['endpoint'] )
        && '' !== (string) $settings['token'];
    echo '<p><strong>Envío automático:</strong> ' . ( $ready ? '<span style="color:#16712b">Habilitado y con configuración básica completa</span>' : '<span style="color:#b32d2e">No disponible: revisa habilitación, token, URL, confirmación del contrato y commit=S</span>' ) . '.</p>';
    $trigger_labels = array( 'processing' => 'Procesando', 'completed' => 'Completado', 'both' => 'Procesando o Completado' );
    echo '<p><strong>Evento configurado:</strong> ' . esc_html( isset( $trigger_labels[ $settings['trigger'] ] ) ? $trigger_labels[ $settings['trigger'] ] : $settings['trigger'] ) . '.</p>';
    echo '<form action="' . esc_url( admin_url( 'admin.php' ) ) . '" method="get">';
    echo '<input type="hidden" name="page" value="pya-sag15">';
    wp_nonce_field( 'pya_sag15_diagnostic', 'pya_sag15_diagnostic_nonce' );
    echo '<label for="pya_sag15_diagnostic_id"><strong>Número interno de pedido:</strong> </label> ';
    $sag_diagnostic_nonce = isset( $_GET['pya_sag15_diagnostic_nonce'] )
        ? sanitize_text_field( wp_unslash( $_GET['pya_sag15_diagnostic_nonce'] ) ) : '';
    $sag_diagnostic_valid = '' !== $sag_diagnostic_nonce && (bool) wp_verify_nonce( $sag_diagnostic_nonce, 'pya_sag15_diagnostic' );
    $sag_diagnostic_id = $sag_diagnostic_valid && isset( $_GET['pya_sag15_diagnostic_order'] )
        ? absint( wp_unslash( $_GET['pya_sag15_diagnostic_order'] ) ) : 0;
    echo '<input id="pya_sag15_diagnostic_id" name="pya_sag15_diagnostic_order" min="1" type="number" required value="' . esc_attr( $sag_diagnostic_id ? (string) $sag_diagnostic_id : '' ) . '"> ';
    submit_button( 'Consultar eventos del pedido', 'secondary', 'submit', false );
    echo '</form>';

    if ( isset( $_GET['pya_sag15_diagnostic_order'] ) ) {
        if ( ! $sag_diagnostic_valid ) {
            echo '<div class="notice notice-error"><p>Consulta no autorizada. Vuelve a realizar la búsqueda.</p></div>';
        } else {
            $id = $sag_diagnostic_id;
            $order = wc_get_order( $id );
            if ( ! $order ) {
                echo '<p>No se encontró ese pedido.</p>';
            } else {
                $sent = 'yes' === $order->get_meta( '_pya_sag15_sent', true ) || 'yes' === $order->get_meta( '_erp_sag_enviado', true );
                $uncertain = 'yes' === $order->get_meta( '_pya_sag15_uncertain', true );
                $lock = get_option( 'pya_sag15_lock_' . $id, false );
                echo '<h3>Pedido #' . esc_html( (string) $order->get_order_number() ) . '</h3>';
                echo '<p><strong>Estado actual:</strong> ' . esc_html( wc_get_order_status_name( $order->get_status() ) ) . '.</p>';
                echo '<p><strong>Confirmación SAG guardada:</strong> ' . ( $sent ? 'Sí (no debe reenviarse)' : 'No' ) . '.</p>';
                echo '<p><strong>Envío pendiente de conciliación:</strong> ' . ( $uncertain ? '<strong>Sí: hubo una petición sin confirmación. Revisar SAG antes de cualquier reintento.</strong>' : 'No' ) . '.</p>';
                if ( $lock ) {
                    echo '<p><strong>Advertencia:</strong> existe un bloqueo de envío para este pedido. Puede corresponder a un envío en curso o a una interrupción previa. No se elimina automáticamente.</p>';
                }
                $attempt = $order->get_meta( '_pya_sag15_last_attempt', true );
                $sent_at = $order->get_meta( '_pya_sag15_sent_at', true );
                if ( $attempt ) {
                    echo '<p><strong>Último intento registrado:</strong> ' . esc_html( (string) $attempt ) . '</p>';
                }
                if ( $sent_at ) {
                    echo '<p><strong>Fecha de confirmación:</strong> ' . esc_html( (string) $sent_at ) . '</p>';
                }
                $sag_response = $order->get_meta( '_pya_sag15_last_response', true );
                if ( is_array( $sag_response ) ) {
                    echo '<h4>Última respuesta de SAG (datos sensibles ocultos)</h4>';
                    echo '<table class="widefat striped" style="max-width:1050px"><tbody>';
                    echo '<tr><th style="width:220px">Fecha</th><td>' . esc_html( isset( $sag_response['when'] ) ? $sag_response['when'] : '' ) . '</td></tr>';
                    echo '<tr><th>Código HTTP</th><td>' . esc_html( isset( $sag_response['http'] ) ? (string) $sag_response['http'] : '' ) . '</td></tr>';
                    echo '<tr><th>Resultado interpretado</th><td><code>' . esc_html( isset( $sag_response['result'] ) ? $sag_response['result'] : '' ) . '</code></td></tr>';
                    echo '<tr><th>Mensaje del servicio</th><td>' . esc_html( ! empty( $sag_response['message'] ) ? $sag_response['message'] : 'No se recibió un mensaje reconocible.' ) . '</td></tr>';
                    echo '<tr><th>Campos de diagnóstico depurados</th><td><pre style="white-space:pre-wrap;overflow-wrap:anywhere">' . esc_html( ! empty( $sag_response['details'] ) ? $sag_response['details'] : 'No se encontraron campos de error o resultado.' ) . '</pre></td></tr>';
                    echo '</tbody></table>';
                    echo '<p><em>Se guarda únicamente un resumen filtrado de la última respuesta, nunca el cuerpo íntegro ni las credenciales. «Rechazo reportado» no autoriza reenvío sin conciliar primero en SAG.</em></p>';
                } else {
                    echo '<p><em>No existe una respuesta detallada guardada por esta versión para el pedido. Los mensajes HTTP de versiones anteriores no pueden recuperarse.</em></p>';
                }
                $history = $order->get_meta( '_pya_sag15_diagnostic_history', true );
                if ( ! is_array( $history ) || ! $history ) {
                    echo '<p><strong>Sin eventos registrados por la versión 1.6.3.</strong> Los pedidos anteriores a esta actualización pueden no tener historial. Previsualizar el JSON no genera un evento de envío.</p>';
                } else {
                    echo '<table class="widefat striped" style="max-width:1050px"><thead><tr><th>Fecha / hora WordPress</th><th>Etapa</th><th>Descripción</th></tr></thead><tbody>';
                    foreach ( array_reverse( $history ) as $e ) {
                        echo '<tr><td>' . esc_html( isset( $e['when'] ) ? $e['when'] : '' ) . '</td><td><code>' . esc_html( isset( $e['code'] ) ? $e['code'] : '' ) . '</code></td><td>' . esc_html( isset( $e['message'] ) ? $e['message'] : '' ) . '</td></tr>';
                    }
                    echo '</tbody></table>';
                }
            }
        }
    }
    $recent = get_option( 'pya_sag15_diagnostic_recent', array() );
    if ( is_array( $recent ) && $recent ) {
        echo '<h3>Últimos eventos registrados</h3><table class="widefat striped" style="max-width:1050px"><thead><tr><th>Hora</th><th>Pedido</th><th>Etapa</th><th>Resultado</th></tr></thead><tbody>';
        foreach ( array_reverse( array_slice( $recent, -15 ) ) as $event ) {
            echo '<tr><td>' . esc_html( isset( $event['when'] ) ? $event['when'] : '' ) . '</td><td>#' . esc_html( isset( $event['order_id'] ) ? (string) $event['order_id'] : '' ) . '</td><td><code>' . esc_html( isset( $event['code'] ) ? $event['code'] : '' ) . '</code></td><td>' . esc_html( isset( $event['message'] ) ? $event['message'] : '' ) . '</td></tr>';
        }
        echo '</tbody></table>';
    }
    echo '<p><em>Registros técnicos adicionales: WooCommerce → Estado → Registros → integracion-erp-sag. Ninguna de estas consultas genera un POST.</em></p>';
}

function pya_sag15_send_order( $order_id ) {
    if ( ! function_exists( 'wc_get_order' ) ) {
        return;
    }
    $order = wc_get_order( $order_id );
    if ( ! $order ) {
        return;
    }
    $hook = current_filter();
    $s = pya_sag15_settings();
    // Defensa adicional si un tercero llama esta función desde un hook no configurado.
    if ( 'both' !== $s['trigger'] && 'woocommerce_order_status_' . $s['trigger'] !== $hook ) {
        return;
    }
    // No contaminar el historial con transiciones repetidas tras una confirmación.
    if ( 'yes' === $order->get_meta( '_pya_sag15_sent', true ) || 'yes' === $order->get_meta( '_erp_sag_enviado', true ) ) {
        return;
    }
    // Un POST sin confirmación es un estado de conciliación, no un nuevo intento.
    if ( 'yes' === $order->get_meta( '_pya_sag15_uncertain', true ) ) {
        $history = $order->get_meta( '_pya_sag15_diagnostic_history', true );
        $last = is_array( $history ) && $history ? end( $history ) : null;
        if ( ! is_array( $last ) || 'bloqueado_por_conciliar' !== ( isset( $last['code'] ) ? $last['code'] : '' ) ) {
            pya_sag15_audit( $order, 'bloqueado_por_conciliar', 'Existe un envío anterior sin confirmación; debes verificarlo en SAG antes de reintentar.', 'warning', true );
        }
        return;
    }
    $status = 'woocommerce_order_status_processing' === $hook ? 'Procesando' : 'Completado';
    pya_sag15_audit( $order, 'evento_recibido', 'WooCommerce ejecutó el evento configurado ' . $hook . ' (' . $status . ').' );
    if ( 'yes' !== $s['enabled'] ) {
        pya_sag15_audit( $order, 'omitido_desactivado', 'Evento recibido, pero el envío automático está deshabilitado.', 'warning', true );
        return;
    }
    if ( 'yes' !== $s['contract_confirmed'] || 'S' !== $s['realizarCommit'] || ! pya_sag15_valid_endpoint( $s['endpoint'] ) || '' === (string) $s['token'] ) {
        pya_sag15_audit( $order, 'omitido_configuracion', 'Evento recibido, pero falta token, URL válida, confirmación del contrato o commit=S.', 'warning', true );
        return;
    }
    // Las marcas de envío y conciliación se comprobaron antes de auditar el evento.
    $lock = 'pya_sag15_lock_' . absint( $order_id );
    if ( ! add_option( $lock, (string) time(), '', 'no' ) ) {
        pya_sag15_audit( $order, 'bloqueado_concurrencia', 'Existe un bloqueo de envío. Puede haber otra solicitud en curso; revisa SAG.', 'warning', true );
        return;
    }
    try {
        $order = wc_get_order( $order_id );
        if ( ! $order || 'yes' === $order->get_meta( '_pya_sag15_sent', true ) || 'yes' === $order->get_meta( '_erp_sag_enviado', true ) ) {
            return;
        }
        $movement = pya_sag15_build_movement( $order );
        if ( is_wp_error( $movement ) ) {
            pya_sag15_audit( $order, 'json_no_construido', 'No se envió. ' . $movement->get_error_message(), 'error', true );
            return;
        }
        $body = wp_json_encode( pya_sag15_build_request( $movement, $s['token'] ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
        if ( ! $body ) {
            pya_sag15_audit( $order, 'json_invalido', 'No se pudo codificar el JSON. No se realizó POST.', 'error', true );
            return;
        }
        // Se guarda el comienzo del intento ANTES del POST para diagnosticar timeouts.
        $order->update_meta_data( '_pya_sag15_last_attempt', current_time( 'mysql' ) );
        $order->save();
        pya_sag15_audit( $order, 'intento_post', 'Se inicia la solicitud POST de inserción a SAG. Esperando respuesta.', 'info', true );
        // Nunca registrar el token, JSON de solicitud, NIT ni cuerpo bruto del servicio.
        $response = wp_safe_remote_post( $s['endpoint'], array(
            'headers'     => array( 'Content-Type' => 'application/json', 'Accept' => 'application/json' ),
            'body'        => $body,
            'timeout'     => 30,
            'redirection' => 0,
        ) );
        $parsed = sag_erp_describe_http_result( $response, $s['token'] );
        $http = (int) $parsed['http'];
        // Se conserva exclusivamente un resumen depurado en metadatos privados
        // del pedido. No se guarda el body bruto, el token ni el JSON enviado.
        $order->update_meta_data( '_pya_sag15_last_response', $parsed );
        $order->update_meta_data( '_pya_sag15_last_http', $http );
        $order->save();
        if ( 'enviado_confirmado' !== $parsed['result'] ) {
            // Sin confirmación de escritura NO asumimos que es seguro reintentar,
            // incluso si el servidor devolvió HTTP 400 y mensaje de rechazo.
            $order->update_meta_data( '_pya_sag15_uncertain', 'yes' );
            $order->update_meta_data( '_pya_sag15_last_attempt', current_time( 'mysql' ) );
            $order->save();
            $brief = '' !== $parsed['message'] ? ' Detalle SAG: ' . substr( $parsed['message'], 0, 140 ) . '.' : '';
            if ( 'rechazo_reportado' === $parsed['result'] ) {
                pya_sag15_audit( $order, 'rechazo_reportado', 'SAG devolvió un rechazo o HTTP ' . $http . '.' . $brief . ' Reenvío bloqueado hasta conciliar en ERP.', 'error', true );
            } else {
                pya_sag15_audit( $order, 'sin_confirmacion', 'No se confirmó la inserción en SAG (HTTP ' . $http . ').' . $brief . ' Reenvío bloqueado hasta conciliar en ERP.', 'error', true );
            }
            return;
        }
        $order->update_meta_data( '_pya_sag15_sent', 'yes' );
        $order->update_meta_data( '_erp_sag_enviado', 'yes' );
        $order->update_meta_data( '_pya_sag15_sent_at', current_time( 'mysql' ) );
        $order->save();
        pya_sag15_audit( $order, 'enviado_confirmado', 'SAG confirmó el registro del pedido. HTTP ' . $http . '.', 'info', true );
    } finally {
        delete_option( $lock );
    }
}
/**
 * Suscribe sólo el disparador elegido en la pantalla de ajustes.
 * WooCommerce seguirá emitiendo sus eventos propios para cada transición,
 * pero este plugin no recibirá ni auditará el estado no seleccionado.
 * El modo 'both' permanece disponible para instalaciones que lo necesiten.
 */
function pya_sag15_register_selected_order_hooks() {
    $settings = pya_sag15_settings();
    $trigger = isset( $settings['trigger'] ) ? $settings['trigger'] : 'completed';
    if ( 'processing' === $trigger || 'both' === $trigger ) {
        add_action( 'woocommerce_order_status_processing', 'pya_sag15_send_order', 10, 1 );
    }
    if ( 'completed' === $trigger || 'both' === $trigger ) {
        add_action( 'woocommerce_order_status_completed', 'pya_sag15_send_order', 10, 1 );
    }
}
pya_sag15_register_selected_order_hooks();

function sag_erp_privacy_policy_suggestion() {
    if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
        wp_add_privacy_policy_content(
            'Integración SAG ERP',
            '<p>Si el administrador activa la integración SAG ERP, los datos necesarios de los pedidos, incluidos NIT o cédula del cliente, fecha, referencias, cantidades, precios, descuentos e impuestos, se transmiten al servidor SAG REST configurado para la facturación. Los tokens se guardan en opciones privadas del sitio y no se incluyen en las previsualizaciones. Consulte la <a href="https://pya.com.co/politica-de-privacidad/">política de privacidad de P&amp;A Soluciones Integradas S.A.S.</a> y el contrato de servicio aplicable.</p>'
        );
    }
}
add_action( 'admin_init', 'sag_erp_privacy_policy_suggestion' );

add_action( 'admin_notices', function () {
    if ( current_user_can( 'manage_options' ) && ! class_exists( 'WooCommerce' ) ) {
        echo '<div class="notice notice-error"><p>WooCommerce - Integración SAG REST requiere que WooCommerce esté instalado y activo.</p></div>';
    }
} );

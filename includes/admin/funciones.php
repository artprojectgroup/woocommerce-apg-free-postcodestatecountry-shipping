<?php
/**
 * Funciones auxiliares para el método de envío gratuito APG Free Shipping para WooCommerce.
 *
 * Este archivo contiene las funciones principales para mostrar el icono personalizado,
 * gestionar la caché y filtrar métodos de pago/envío en WooCommerce, además de utilidades
 * para compatibilidad con WC Blocks, control de cachés y optimización de configuración.
 *
 * @package WC-APG-Free-Shipping
 * @author Art Project Group
 */

// Igual no deberías poder abrirme.
defined( 'ABSPATH' ) || exit;

/**
 * Obtiene las pasarelas de pago activas sin depender de su disponibilidad en checkout.
 *
 * @return array<string, string>
 */
if ( ! function_exists( 'apg_free_shipping_dame_pasarelas_activas' ) ) {
function apg_free_shipping_dame_pasarelas_activas() {
    if ( ! function_exists( 'WC' ) ) {
        return [];
    }

    $payment_gateways = WC()->payment_gateways();
    if ( empty( $payment_gateways ) || ! is_object( $payment_gateways ) || ! method_exists( $payment_gateways, 'payment_gateways' ) ) {
        return [];
    }

    $gateways = $payment_gateways->payment_gateways();
    if ( empty( $gateways ) || ! is_array( $gateways ) ) {
        return [];
    }

    $medios_de_pago = [];
    foreach ( $gateways as $gateway ) {
        if ( ! is_object( $gateway ) || empty( $gateway->id ) ) {
            continue;
        }

        if ( isset( $gateway->enabled ) && 'yes' !== $gateway->enabled ) {
            continue;
        }

        $medios_de_pago[ $gateway->id ] = method_exists( $gateway, 'get_title' ) ? $gateway->get_title() : $gateway->id;
    }

    return $medios_de_pago;
}
}

/**
 * Devuelve la ruta local de un archivo a partir de su URL, si pertenece a esta instalación.
 *
 * @param string $url URL del archivo.
 * @return string Ruta absoluta legible, o cadena vacía si el archivo no es local.
 */
if ( ! function_exists( 'apg_free_shipping_dame_ruta_local' ) ) {
function apg_free_shipping_dame_ruta_local( $url ) {
    if ( ! is_string( $url ) || '' === $url ) {
        return '';
    }

    $url    = strtok( $url, '?' ); // Descarta la cadena de consulta.
    $bases  = [];

    // De la más concreta a la más general, para que gane la primera coincidencia.
    $subidas    = wp_upload_dir();
    if ( ! empty( $subidas[ 'baseurl' ] ) && ! empty( $subidas[ 'basedir' ] ) ) {
        $bases[ $subidas[ 'baseurl' ] ] = $subidas[ 'basedir' ];
    }
    $bases[ content_url() ]     = WP_CONTENT_DIR;
    $bases[ includes_url() ]    = ABSPATH . WPINC;
    $bases[ site_url( '/' ) ]   = ABSPATH;

    foreach ( $bases as $base_url => $base_directorio ) {
        // Compara sin esquema para que http/https no impidan la coincidencia.
        $base_sin_esquema   = preg_replace( '#^https?:#', '', $base_url );
        $url_sin_esquema    = preg_replace( '#^https?:#', '', $url );

        if ( '' !== $base_sin_esquema && 0 === strpos( $url_sin_esquema, $base_sin_esquema ) ) {
            $ruta   = rtrim( $base_directorio, '/\\' ) . '/' . ltrim( substr( $url_sin_esquema, strlen( $base_sin_esquema ) ), '/' );
            if ( is_readable( $ruta ) && ! is_dir( $ruta ) ) {
                return $ruta;
            }
        }
    }

    return '';
}
}

/**
 * Obtiene el ancho y el alto de la imagen del icono del método de envío.
 *
 * Resuelve primero la ruta local del archivo cuando la URL pertenece a esta instalación
 * —el caso habitual, incluida la imagen por defecto del plugin— para no hacer ninguna
 * petición HTTP. Solo descarga la imagen cuando es remota, con un tiempo de espera corto
 * en lugar de los 300 segundos por defecto de download_url(), y cachea el tamaño por URL:
 * esto se ejecuta al pintar el carrito y no puede quedarse esperando a un servidor ajeno.
 *
 * @param string $icon_url URL de la imagen.
 * @return array Ancho y alto, o [ null, null ] si no se han podido determinar.
 */
if ( ! function_exists( 'apg_free_shipping_dame_tamano_icono' ) ) {
function apg_free_shipping_dame_tamano_icono( $icon_url ) {
    $cache_key  = 'apg_free_shipping_tamano_' . md5( $icon_url );
    $tamano     = get_transient( $cache_key );

    if ( is_array( $tamano ) && isset( $tamano[ 0 ], $tamano[ 1 ] ) ) {
        return [ $tamano[ 0 ] ? (int) $tamano[ 0 ] : null, $tamano[ 1 ] ? (int) $tamano[ 1 ] : null ];
    }

    $ancho  = null;
    $alto   = null;
    $ruta   = apg_free_shipping_dame_ruta_local( $icon_url );

    if ( $ruta ) {
        $size   = wp_getimagesize( $ruta );
        if ( is_array( $size ) ) {
            list( $ancho, $alto )   = $size;
        }
    } else {
        // Procesa imagen remota y obtiene su tamaño.
        require_once ABSPATH . 'wp-admin/includes/file.php'; // Asegura que download_url() existe.
        $icon_temp  = download_url( $icon_url, 5 );

        if ( ! is_wp_error( $icon_temp ) ) {
            $size   = wp_getimagesize( $icon_temp );
            if ( is_array( $size ) ) {
                list( $ancho, $alto )   = $size;
            }
            wp_delete_file( $icon_temp );
        }
    }

    // Un tamaño válido se cachea una semana; uno fallido solo una hora, para reintentarlo pronto.
    set_transient( $cache_key, [ (int) $ancho, (int) $alto ], ( $ancho && $alto ) ? WEEK_IN_SECONDS : HOUR_IN_SECONDS );

    return [ $ancho, $alto ];
}
}

/**
 * Muestra el icono y la etiqueta personalizada para el método de envío gratuito en WooCommerce.
 *
 * Construye una etiqueta con icono, título, precio (si aplica) y el tiempo estimado de entrega,
 * según la configuración del método de envío. Usa caché transitoria para optimizar el rendimiento.
 *
 * @param string             $etiqueta Etiqueta original del método de envío.
 * @param WC_Shipping_Rate   $metodo   Objeto del método de envío.
 * @return string Etiqueta personalizada con icono, título y/o detalles de entrega.
 */
if ( ! function_exists( 'apg_free_shipping_icono' ) ) {
function apg_free_shipping_icono( $etiqueta, $metodo ) {
    // Previene errores y compatibilidad con WC - APG Weight Shipping.
    if ( ! isset( $metodo->instance_id ) || ! isset( $metodo->cost ) || $metodo->cost > 0 ) {
        return $etiqueta;
    }

    // Variables.
    $instance_id = $metodo->instance_id;
    $cache_key   = "apg_free_shipping_icono_{$instance_id}";
    
    // Intenta obtener desde caché.
    $etiqueta_cacheada  = get_transient( $cache_key );
    if ( false !== $etiqueta_cacheada ) {
        return $etiqueta_cacheada;
    }
    
    // Obtiene configuración del método de envío.
    $opcion_bruta               = get_option( "woocommerce_apg_free_shipping_{$instance_id}_settings" );
    $apg_free_shipping_settings = is_array( $opcion_bruta ) ? $opcion_bruta : maybe_unserialize( $opcion_bruta );
    
    // Previene errores.
    if ( ! is_array( $apg_free_shipping_settings ) || ! isset( $apg_free_shipping_settings[ 'precio' ] ) ) {
		return $etiqueta;
	}

    // Precio y título.
    $precio = ( $apg_free_shipping_settings[ 'precio' ] === 'yes' ) ? ': ' . wc_price( $metodo->cost ) : '';
    $titulo = apply_filters( 'apg_free_shipping_label', $metodo->label, $metodo);

    // ¿Mostramos el icono?.
    $icon_url       = $apg_free_shipping_settings[ 'icono' ] ?? '';
    $mostrar_icono  = $apg_free_shipping_settings[ 'muestra_icono' ] ?? '';
    
    // Construye el icono si aplica.
    $imagen = '';
    if ( ! empty( $icon_url ) && filter_var( $icon_url, FILTER_VALIDATE_URL ) && $mostrar_icono !== 'no' ) {
        // Obtiene el tamaño de la imagen sin descargarla en cada cálculo de envío.
        list( $ancho, $alto )   = apg_free_shipping_dame_tamano_icono( $icon_url );

        // Construye la etiqueta <img>.
        // phpcs:ignore PluginCheck.CodeAnalysis.ImageFunctions.NonEnqueuedImage -- Static plugin image
        $imagen = '<img class="apg_free_shipping_icon apg_icon" src="' . esc_url( $icon_url ) . '"';
        $imagen .= $ancho ? ' width="' . intval( $ancho ) . '"' : '';
        $imagen .= $alto  ? ' height="' . intval( $alto ) . '"' : '';
        $imagen .= ' style="display:inline;" />';
    }

    // Construye la etiqueta.
    if ( $imagen && $mostrar_icono === 'delante' ) {
        $nueva_etiqueta = $imagen . ' ' . $titulo . $precio;
    } elseif ( $imagen && $mostrar_icono === 'detras' ) {
        $nueva_etiqueta = $titulo . ' ' . $imagen . $precio;
    } elseif ( $imagen ) {
        $nueva_etiqueta = $imagen . $precio;
    } else {
        $nueva_etiqueta = $titulo . $precio;
    }

    // Tiempo de entrega.
    $texto_entrega  = '';
    if ( ! empty( $apg_free_shipping_settings[ 'entrega' ] ) ) {
		// translators: %s: estimated delivery time defined in shipping settings.
        $texto_entrega  = apply_filters( 'apg_free_shipping_delivery', true ) ? sprintf( __( 'Estimated delivery time: %s', 'woocommerce-apg-free-postcodestatecountry-shipping' ), wp_kses_post( $apg_free_shipping_settings[ 'entrega' ] ) ) : wp_kses_post( $apg_free_shipping_settings[ 'entrega' ] );
        $nueva_etiqueta .= '<br /><small class="apg_free_shipping_delivery">' . $texto_entrega . '</small>';
    }

    $nueva_etiqueta	= apply_filters( 'apg_free_shipping_final_label', $nueva_etiqueta, $titulo, $precio, $imagen, $texto_entrega, $metodo );
	
    // Guarda en caché la etiqueta final.
    set_transient( $cache_key, $nueva_etiqueta, HOUR_IN_SECONDS );

    return $nueva_etiqueta;
}
}
if ( function_exists( 'apg_free_shipping_icono' ) ) {
    add_filter( 'woocommerce_cart_shipping_method_full_label', 'apg_free_shipping_icono', PHP_INT_MAX, 2 );
}

/**
 * Oculta todos los métodos de envío excepto el gratuito cuando está disponible.
 *
 * @param array $envios Métodos de envío disponibles en el carrito/checkout.
 * @return array Métodos de envío filtrados.
 */
function apg_free_shipping_oculta_envios( $envios ) {
	$envio_gratis = [];

	foreach ( $envios as $clave => $envio ) {
        if ( 'apg_free_shipping' === $envio->method_id || ( isset( $envio->cost ) && floatval( $envio->cost ) === 0.0 ) ) {
			$envio_gratis[ $clave ] = $envio;
		}
	}
 
	return ! empty( $envio_gratis ) ? $envio_gratis : $envios;
}

/**
 * Añade el método de envío APG Free Shipping a WooCommerce.
 *
 * @param array $methods Lista de métodos de envío registrados.
 * @return array Lista modificada de métodos de envío.
 */
function apg_free_shipping_anade_gastos_de_envio( $methods ) {
    $methods[ 'apg_free_shipping' ] = 'WC_apg_free_shipping';

    return $methods;
}
add_filter( 'woocommerce_shipping_methods', 'apg_free_shipping_anade_gastos_de_envio' );

/**
 * Filtra los métodos de pago disponibles según la configuración del método de envío.
 *
 * @param array $medios Métodos de pago disponibles.
 * @return array Métodos de pago filtrados.
 */
function apg_free_shipping_filtra_medios_de_pago( $medios ) {
    $apg_free_shipping_settings	= apg_free_shipping_dame_configuracion();

    // Sin ajustes no hay nada que filtrar: evita leer un índice sobre un valor que no es array.
    if ( ! is_array( $apg_free_shipping_settings ) ) {
        return $medios;
    }

    if ( ! empty( $apg_free_shipping_settings[ 'pago' ] ) && $apg_free_shipping_settings[ 'pago' ][ 0 ] !== 'todos' ) {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Lectura del método de pago elegido en el formulario del pago para filtrar la lista mostrada; no se modifica ningún dato.
        if ( isset( $_POST[ 'payment_method' ] ) && ! $medios ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Lectura del método de pago elegido en el formulario del pago para filtrar la lista mostrada; no se modifica ningún dato.
            $medios = array_map( 'sanitize_text_field', (array) wp_unslash( $_POST[ 'payment_method' ] ) );
        }
        foreach ( $medios as $nombre => $medio ) {
            if ( is_array( $apg_free_shipping_settings[ 'pago' ] ) ) {
				if ( ! in_array( $nombre, $apg_free_shipping_settings[ 'pago' ], true ) ) {
                    unset( $medios[ $nombre ] );
                }
            } else { 
                if ( $nombre !== $apg_free_shipping_settings[ 'pago' ] ) {
                    unset( $medios[ $nombre ] );
                }
            }
        }
    }

    return $medios;
}
add_filter( 'woocommerce_available_payment_gateways', 'apg_free_shipping_filtra_medios_de_pago' );

/**
 * Recopila y cachea los métodos de pago y las zonas de envío disponibles en WooCommerce.
 *
 * Guarda en transients la información relevante para su reutilización.
 *
 * @return void
 */
function apg_free_shipping_toma_de_datos() {	
    global $apg_free_shipping_collecting_data;
    global $apg_free_shipping_loading_shipping_methods;

    if ( ! empty( $apg_free_shipping_collecting_data ) ) {
        return;
    }
    $apg_free_shipping_collecting_data = true;

    // Obtiene los métodos de pago.
    try {
        $medios_de_pago = get_transient( 'apg_free_shipping_metodos_de_pago' );
        if ( empty( $apg_free_shipping_loading_shipping_methods ) && ( false === $medios_de_pago || ! is_array( $medios_de_pago ) || empty( $medios_de_pago ) ) ) {
            $medios_de_pago = apg_free_shipping_dame_pasarelas_activas();

            set_transient( 'apg_free_shipping_metodos_de_pago', $medios_de_pago, 30 * DAY_IN_SECONDS ); // Guarda la caché durante un mes.
        }

        // Obtiene las zonas de envío.
        $zonas_de_envio = get_transient( 'apg_free_shipping_zonas_de_envio' );
        if ( false === $zonas_de_envio ) {
            $zonas_de_envio = [];
            foreach ( WC_Shipping_Zones::get_zones() as $zona ) {
                $metodos    = [];
                foreach ( $zona[ 'shipping_methods' ] as $metodo ) {
                    $metodos[]      = [
                        'id'           => $metodo->id,
                        'instance_id'  => $metodo->instance_id,
                        'method_id'    => is_object( $metodo ) && method_exists( $metodo, 'get_method_id' ) && $metodo->get_method_id() ? $metodo->get_method_id() : ( isset( $metodo->id ) ? $metodo->id : '' ),
                        'title'        => isset( $metodo->instance_settings[ 'title' ] ) ? $metodo->instance_settings[ 'title' ] : $metodo->get_method_title(),
                    ];
                }

                $zonas_de_envio[]   = [
                    'id'               => $zona[ 'id' ],
                    'zone_name'        => $zona[ 'zone_name' ],
                    'shipping_methods' => $metodos,
                ];
            }

            set_transient( 'apg_free_shipping_zonas_de_envio', $zonas_de_envio, 30 * DAY_IN_SECONDS ); // Guarda la caché durante un mes.
        }
    } finally {
        $apg_free_shipping_collecting_data = false;
    }
}

/**
 * Ejecuta la actualización de métodos de pago y zonas de envío solo en los contextos adecuados (frontend o admin).
 *
 * @return void
 */function apg_free_shipping_condicional_toma_de_datos() {
    //  Ejecutar solo en frontend con carrito o checkout activo.
    if ( ! is_admin() && ( is_cart() || is_checkout() || defined( 'WC_DOING_AJAX' ) ) ) {
        apg_free_shipping_toma_de_datos();
        return;
    }

    //  Ejecutar también en el backend SOLO cuando estás en configuración de envío.
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Solo se comprueba en qué pantalla del escritorio estamos para decidir si refrescar la caché; no se modifica ningún dato.
    if ( is_admin() && isset( $_GET[ 'page' ], $_GET[ 'tab' ], $_GET[ 'instance_id' ] ) && 'wc-settings' === sanitize_text_field( wp_unslash( $_GET[ 'page' ] ) ) && 'shipping' === sanitize_text_field( wp_unslash( $_GET[ 'tab' ] ) ) && absint( $_GET[ 'instance_id' ] ) ) {
        apg_free_shipping_toma_de_datos();
    }
}
add_action( 'init', 'apg_free_shipping_condicional_toma_de_datos', 5 );

/**
 * Filtra y gestiona los gastos de envío mostrados al usuario según las configuraciones avanzadas.
 *
 * @param array $envios Array de paquetes de envío de WooCommerce.
 * @return array Paquetes de envío filtrados.
 */
function apg_free_shipping_gestiona_envios( $envios ) {
    $id = [];

    if ( function_exists( 'WC' ) && WC()->session ) {
        $chosen = WC()->session->get( 'chosen_shipping_methods' );
        if ( ! empty( $chosen ) && isset( $chosen[ 0 ] ) ) {
            $id = explode( ':', $chosen[ 0 ] );
        }
    }
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Lectura del método de envío elegido en el formulario del pago para filtrar la lista mostrada; no se modifica ningún dato.
    if ( empty( $id ) && isset( $_POST[ 'shipping_method' ][ 0 ] ) ) {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Lectura del método de envío elegido en el formulario del pago para filtrar la lista mostrada; no se modifica ningún dato.
        $id = explode( ':', sanitize_text_field( wp_unslash( $_POST[ 'shipping_method' ][ 0 ] ) ) );
    }

    // Sólo si el método elegido es de este plugin: con WC - APG Weight Shipping activo, el suyo no se toca.
    if ( ! isset( $id[ 1 ] ) || 'apg_free_shipping' !== $id[ 0 ] ) {
        return $envios;
    }

    $opcion = get_option( 'woocommerce_apg_free_shipping_' . absint( $id[ 1 ] ) . '_settings' );
    $apg_free_shipping_settings = is_array( $opcion ) ? $opcion : maybe_unserialize( $opcion );
    
    if ( isset( $apg_free_shipping_settings[ 'envio' ] ) && is_array( $apg_free_shipping_settings[ 'envio' ] ) && ! empty( $apg_free_shipping_settings[ 'envio' ] ) ) {
        if ( isset( $envios[ 0 ] ) && is_array( $envios[ 0 ] ) && isset( $envios[ 0 ][ 'rates' ] ) ) {
            foreach ( $envios[ 0 ][ 'rates' ] as $clave => $envio ) {
                foreach( $apg_free_shipping_settings[ 'envio' ] as $metodo ) {
                    if ( $metodo !== 'todos' ) {
                        if ( ( $metodo === 'ninguno' && $id[ 1 ] != $envio->instance_id ) || ( ! in_array( $envio->instance_id, $apg_free_shipping_settings[ 'envio' ] ) && $id[ 1 ] != $envio->instance_id ) ) {
                            unset( $envios[ 0 ][ 'rates' ][ $clave ] );
                        }
                    }
                }
            }
        }
    }
    
    return $envios;
}
add_filter( 'woocommerce_shipping_packages', 'apg_free_shipping_gestiona_envios', 20, 1 );
add_filter( 'woocommerce_cart_shipping_packages', 'apg_free_shipping_gestiona_envios', 20, 1 );

/**
 * Obtiene la configuración del método de envío seleccionado según el contexto actual.
 *
 * @return array Configuración del método de envío o array vacío si no está disponible.
 */
function apg_free_shipping_dame_configuracion() {
    $id = [];

    // Corrección propuesta por @rabbitshavefangs en https://wordpress.org/support/topic/problem-in-line-50-of-functiones-php/
    if ( isset( WC()->session ) && is_object( WC()->session ) ) {
        $chosen_shipping_methods = WC()->session->get( 'chosen_shipping_methods' );
        if ( ! empty( $chosen_shipping_methods[ 0 ] ) ) {
            $id = explode( ":", $chosen_shipping_methods[ 0 ] );
        }
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Lectura del método de envío elegido en el formulario del pago para filtrar la lista mostrada; no se modifica ningún dato.
    } elseif ( isset( $_POST[ 'shipping_method' ][ 0 ] ) ) {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Lectura del método de envío elegido en el formulario del pago para filtrar la lista mostrada; no se modifica ningún dato.
        $id = explode( ":", sanitize_text_field( wp_unslash( $_POST[ 'shipping_method' ][ 0 ] ) ) );
    } else {
        return [];
    }

    // Sólo si el método elegido es de este plugin: con WC - APG Weight Shipping activo, el suyo no se toca.
    if ( empty( $id[ 1 ] ) || 'apg_free_shipping' !== $id[ 0 ] ) {
        return [];
    }

    // El identificador llega desde la sesión o desde el formulario del pago, así que se fuerza
    // a entero: sin esto compone el nombre de cualquier otra opción de la base de datos.
    $opcion                     = get_option( 'woocommerce_apg_free_shipping_' . absint( $id[ 1 ] ) . '_settings' );
    $apg_free_shipping_settings = is_array( $opcion ) ? $opcion : maybe_unserialize( $opcion );

    return is_array( $apg_free_shipping_settings ) ? $apg_free_shipping_settings : [];
}

/**
 * Elimina la caché del icono del método de envío cuando se actualizan los ajustes.
 *
 * @param string $option    Nombre de la opción actualizada.
 * @param mixed  $old_value Valor antiguo.
 * @param mixed  $value     Valor nuevo.
 * @return void
 */
function apg_free_shipping_borra_cache_icono_dinamico( $option, $old_value, $value ) {
	if ( strpos( $option, 'woocommerce_apg_free_shipping_' ) === 0 && strpos( $option, '_settings' ) !== false ) {
		// Extrae el instance_id desde la opción.
		if ( preg_match( '/woocommerce_apg_free_shipping_(\d+)_settings/', $option, $matches ) ) {
			$instance_id = $matches[ 1 ];
			$cache_key   = "apg_free_shipping_icono_{$instance_id}";
			delete_transient( $cache_key );
		}
	}
}
add_action( 'updated_option', 'apg_free_shipping_borra_cache_icono_dinamico', 10, 3 );

/**
 * Elimina la caché de taxonomías de producto (categoría o etiqueta) cuando se editan o eliminan términos.
 *
 * @param int    $term_id   ID del término.
 * @param int    $tt_id     Term taxonomy ID.
 * @param string $taxonomy  Nombre de la taxonomía.
 * @return void
 */
function apg_free_shipping_borra_cache_taxonomias_producto( $term_id, $tt_id, $taxonomy ) {
	if ( in_array( $taxonomy, [ 'product_cat', 'product_tag' ], true ) ) {
		delete_transient( 'apg_free_shipping_' . $taxonomy );
	} elseif ( 0 === strpos( (string) $taxonomy, 'pa_' ) ) {
		// Los valores (términos) de un atributo forman parte de la caché de atributos.
		delete_transient( 'apg_free_shipping_atributos' );
	}
}
add_action( 'created_term', 'apg_free_shipping_borra_cache_taxonomias_producto', 10, 3 );
add_action( 'edited_term', 'apg_free_shipping_borra_cache_taxonomias_producto', 10, 3 );
add_action( 'delete_term', 'apg_free_shipping_borra_cache_taxonomias_producto', 10, 3 );

/**
 * Elimina la caché de clases de envío cuando se guardan o eliminan clases.
 *
 * @return void
 */
function apg_free_shipping_borra_cache_clases_envio() {
	delete_transient( 'apg_free_shipping_clases_envio' );
}
add_action( 'woocommerce_shipping_classes_save_class', 'apg_free_shipping_borra_cache_clases_envio' );
add_action( 'woocommerce_shipping_classes_delete_class', 'apg_free_shipping_borra_cache_clases_envio' );

/**
 * Elimina la caché de roles de usuario cuando se actualiza el perfil o se registra un nuevo usuario.
 *
 * @return void
 */
function apg_free_shipping_borra_cache_roles_usuario() {
	delete_transient( 'apg_free_shipping_roles_usuario' );
}
add_action( 'profile_update', 'apg_free_shipping_borra_cache_roles_usuario' );
add_action( 'user_register', 'apg_free_shipping_borra_cache_roles_usuario' );
// Los roles se suelen registrar o eliminar al activar/desactivar plugins.
add_action( 'activated_plugin', 'apg_free_shipping_borra_cache_roles_usuario' );
add_action( 'deactivated_plugin', 'apg_free_shipping_borra_cache_roles_usuario' );

/**
 * Elimina la caché de métodos de pago cuando se actualiza el orden o la configuración de pasarelas.
 *
 * @return void
 */
function apg_free_shipping_borra_cache_metodos_pago() {
	delete_transient( 'apg_free_shipping_metodos_de_pago' );
}
add_action( 'update_option_woocommerce_gateway_order', 'apg_free_shipping_borra_cache_metodos_pago' );
add_action( 'woocommerce_update_options_payment_gateways', 'apg_free_shipping_borra_cache_metodos_pago' );

/**
 * Elimina la caché de envíos: la lista global de zonas, la lista de métodos de cada
 * instancia y la wp_cache de zona por instancia.
 *
 * Se recorren los instance_id reales de la tabla de métodos de zona en lugar de
 * wp_load_alloptions(), que no contiene los transients con expiración (autoload «no»)
 * ni los almacenados en un object cache persistente.
 *
 * @return void
 */
function apg_free_shipping_borra_cache_envios() {
	global $wpdb;

	delete_transient( 'apg_free_shipping_zonas_de_envio' );

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- No existe una función alternativa en WooCommerce
	$instancias = $wpdb->get_col( "SELECT instance_id FROM {$wpdb->prefix}woocommerce_shipping_zone_methods;" );

	if ( ! empty( $instancias ) ) {
		foreach ( $instancias as $instancia ) {
			$instancia = absint( $instancia );
			delete_transient( 'apg_free_shipping_metodos_envio_' . $instancia );
			wp_cache_delete( 'apg_zone_' . $instancia, 'apg_free_shipping' );
			wp_cache_delete( 'apg_metodo_' . $instancia, 'apg_free_shipping' );
		}
	}
}
add_action( 'woocommerce_update_options_shipping', 'apg_free_shipping_borra_cache_envios' );
add_action( 'woocommerce_shipping_zone_method_added', 'apg_free_shipping_borra_cache_envios' );
add_action( 'woocommerce_shipping_zone_method_deleted', 'apg_free_shipping_borra_cache_envios' );
add_action( 'woocommerce_shipping_zone_method_status_toggled', 'apg_free_shipping_borra_cache_envios' );
add_action( 'woocommerce_delete_shipping_zone', 'apg_free_shipping_borra_cache_envios' );

/**
 * Elimina la caché de atributos de producto cuando se añade, actualiza o elimina un atributo.
 *
 * @return void
 */
function apg_free_shipping_borra_cache_atributos() {
	delete_transient( 'apg_free_shipping_atributos' );
}
add_action( 'woocommerce_attribute_added', 'apg_free_shipping_borra_cache_atributos', 10 );
add_action( 'woocommerce_attribute_updated', 'apg_free_shipping_borra_cache_atributos', 10 );
add_action( 'woocommerce_attribute_deleted', 'apg_free_shipping_borra_cache_atributos', 10 );


/**
 * Envía una respuesta JSON y termina la ejecución.
 *
 * Envuelve wp_json_encode() y fija el código de estado y cabeceras
 * adecuadas. Diseñada para ser usada por endpoints AJAX del admin.
 *
 * @param mixed $data        Datos a serializar como JSON.
 * @param int   $status_code Código HTTP a devolver. Por defecto 200.
 *
 * @return void
 */
function apg_free_shipping_ajax_json( $data, $status_code = 200 ) {
    // Asegura que las cabeceras y el código HTTP se envían correctamente.
    if ( ! headers_sent() ) {
        status_header( $status_code );
        header( 'Content-Type: application/json; charset=' . get_option( 'blog_charset' ) );
    }
    // Serializa la respuesta y finaliza la ejecución del script.
    echo wp_json_encode( $data );
    wp_die();
}

/**
 * Endpoint AJAX para búsquedas paginadas de términos en selects grandes.
 *
 * Fuentes soportadas vía `$_GET['source']`:
 * - 'categories'  → taxonomy: product_cat
 * - 'tags'        → taxonomy: product_tag
 * - 'classes'     → taxonomy: product_shipping_class
 * - 'attributes'  → todas las taxonomías de atributos (wc_get_attribute_taxonomy_names)
 *
 * Parámetros de consulta:
 * - nonce (string)   Nonce de verificación ('apg_ajax_terms').
 * - q (string)       Término de búsqueda (opcional).
 * - page (int)       Página de resultados (>= 1). Tamaño por página: 50.
 *
 * Seguridad:
 * - Verifica nonce y capacidad 'manage_woocommerce'.
 * - Sanitiza todos los parámetros.
 *
 * Respuesta JSON:
 * {
 *   "results": [ {"id": "<term_id>", "text": "<name> (<taxonomy>)"}, ... ],
 *   "pagination": {"more": true|false}
 * }
 *
 * @return void Termina con salida JSON.
 */
function apg_free_shipping_ajax_search_terms() {
    // Verificación de nonce y permisos (solo admin con manage_woocommerce).
    check_ajax_referer( 'apg_ajax_terms', 'nonce' );
    if ( ! current_user_can( 'manage_woocommerce' ) ) {
        apg_free_shipping_ajax_json( [ 'results' => [] ], 403 );
    }
    // Parámetros de entrada saneados y argumentos base para get_terms().
    $source = isset( $_GET['source'] ) ? sanitize_key( wp_unslash( $_GET['source'] ) ) : '';
    $q      = isset( $_GET['q'] ) ? sanitize_text_field( wp_unslash( $_GET['q'] ) ) : '';
    $page   = isset( $_GET['page'] ) ? max( 1, absint( $_GET['page'] ) ) : 1;
    $per    = 50;
    $args   = [
        'hide_empty' => false,
        'search'     => $q,
        'number'     => $per,
        'offset'     => ( $page - 1 ) * $per,
        'orderby'    => 'name',
        'order'      => 'ASC',
    ];

    // Determina las taxonomías a consultar según la fuente solicitada.
    $taxonomies = [];
    switch ( $source ) {
        case 'categories':
            $taxonomies = [ 'product_cat' ];
            break;
        case 'tags':
            $taxonomies = [ 'product_tag' ];
            break;
        case 'classes':
            $taxonomies = [ 'product_shipping_class' ];
            break;
        case 'attributes':
            $taxonomies = function_exists( 'wc_get_attribute_taxonomy_names' ) ? wc_get_attribute_taxonomy_names() : [];
            break;
        default:
            apg_free_shipping_ajax_json( [ 'results' => [] ] );
    }

    // Consulta paginada de términos con búsqueda por nombre.
    $terms = get_terms( [ 'taxonomy' => $taxonomies ] + $args );
    if ( is_wp_error( $terms ) ) {
        apg_free_shipping_ajax_json( [ 'results' => [] ] );
    }

    // Normaliza los resultados al formato esperado por SelectWoo.
    $results = [];
    foreach ( $terms as $t ) {
        $results[] = [ 'id' => (string) $t->term_id, 'text' => $t->name . ( $t->taxonomy ? ' (' . $t->taxonomy . ')' : '' ) ];
    }

    // Devuelve resultados y paginación ("more" = true si hay más páginas).
    apg_free_shipping_ajax_json( [ 'results' => $results, 'pagination' => [ 'more' => count( $terms ) === $per ] ] );
}
add_action( 'wp_ajax_apg_free_shipping_search_terms', 'apg_free_shipping_ajax_search_terms' );

/**
 * Devuelve el aviso de «te faltan X para el envío gratis» para el carrito actual.
 *
 * Busca los métodos de este plugin de la zona que corresponde al primer paquete del carrito y,
 * entre los que tienen el aviso activado, se queda con el que pide menos para llegar al mínimo.
 * La evaluación es la misma que decide si el envío gratis aparece (apg_free_shipping_evalua()),
 * así que el aviso desaparece justo cuando el método se muestra. No hay aviso si cualquier
 * método gratuito de la zona ya está disponible, ni si lo que lo impide no es el importe.
 *
 * @return string HTML del aviso, o cadena vacía si no hay nada que decir.
 */
function apg_free_shipping_dame_aviso() {
    if ( ! function_exists( 'WC' ) || ! WC()->cart || WC()->cart->is_empty() || ! WC()->cart->needs_shipping() || ! class_exists( 'WC_Shipping_Zones' ) ) {
        return '';
    }

    $paquetes = WC()->cart->get_shipping_packages();
    $paquete  = is_array( $paquetes ) ? reset( $paquetes ) : false;
    if ( empty( $paquete ) ) {
        return '';
    }

    $zona   = WC_Shipping_Zones::get_zone_matching_package( $paquete );
    $falta  = 0.0;
    $metodo = null;
    foreach ( $zona->get_shipping_methods( true ) as $candidato ) {
        if ( ! $candidato instanceof WC_apg_free_shipping ) {
            continue;
        }

        $estado = $candidato->apg_free_shipping_evalua( $paquete );
        if ( $estado[ 'habilitado' ] ) {
            return ''; // El envío ya es gratis.
        }

        if ( 'yes' === $candidato->aviso && $estado[ 'falta' ] > 0 && ( ! $metodo || $estado[ 'falta' ] < $falta ) ) {
            $falta  = $estado[ 'falta' ];
            $metodo = $candidato;
        }
    }

    if ( ! $metodo ) {
        return '';
    }

    $texto  = trim( (string) $metodo->aviso_texto );
    if ( '' === $texto ) {
        // translators: {amount} is a placeholder that must be kept as it is.
        $texto  = __( 'Add {amount} more to your order to get free shipping!', 'woocommerce-apg-free-postcodestatecountry-shipping' );
    }

    // El texto lo escribe el administrador y puede llevar formato; los importes se insertan después
    // de limpiarlo, ya con el marcado de wc_price().
    $aviso  = str_replace(
        [ '{amount}', '{minimum}' ],
        [ wc_price( $falta ), wc_price( (float) $metodo->importe_minimo ) ],
        wp_kses_post( $texto )
    );

    /**
     * Filtra el aviso de «te faltan X para el envío gratis» antes de mostrarlo.
     *
     * @param string               $aviso  HTML del aviso. Cadena vacía para no mostrar nada.
     * @param float                $falta  Importe que falta para llegar al mínimo.
     * @param WC_apg_free_shipping $metodo Método de envío que ha generado el aviso.
     */
    // Se vuelve a limpiar tras el filtro: en los bloques este HTML se inserta tal cual en la página.
    return wp_kses_post( (string) apply_filters( 'apg_free_shipping_notice', $aviso, $falta, $metodo ) );
}

/**
 * Muestra el aviso en el carrito clásico (shortcode).
 *
 * Se imprime como un aviso más de WooCommerce: al cambiar cantidades, cart.js trae la página nueva
 * y repinta los avisos que encuentra en ella, así que el importe se actualiza sin recargar.
 *
 * @return void
 */
function apg_free_shipping_aviso_carrito() {
    $aviso = apg_free_shipping_dame_aviso();
    if ( '' !== $aviso ) {
        wc_print_notice( $aviso, 'notice' );
    }
}
add_action( 'woocommerce_before_cart', 'apg_free_shipping_aviso_carrito', 15 );

/**
 * Pinta la caja del aviso del checkout clásico (shortcode).
 *
 * @return string
 */
function apg_free_shipping_caja_aviso_checkout() {
    $aviso = apg_free_shipping_dame_aviso();

    return '<div class="apg-free-shipping-aviso-checkout">' . ( '' !== $aviso ? wc_print_notice( $aviso, 'notice', [], true ) : '' ) . '</div>';
}

/**
 * Muestra el aviso en el checkout clásico. La caja se pinta siempre, aunque vaya vacía, para que
 * el fragmento de apg_free_shipping_fragmento_checkout() tenga dónde caer.
 *
 * @return void
 */
function apg_free_shipping_aviso_checkout() {
    echo wp_kses_post( apg_free_shipping_caja_aviso_checkout() );
}
add_action( 'woocommerce_before_checkout_form', 'apg_free_shipping_aviso_checkout', 11 );

/**
 * Repinta el aviso del checkout clásico cada vez que WooCommerce recalcula el pedido (cambio de
 * dirección, de método de envío o de cupón), que es cuando puede cambiar lo que falta.
 *
 * @param array $fragmentos Fragmentos que devuelve update_order_review.
 * @return array
 */
function apg_free_shipping_fragmento_checkout( $fragmentos ) {
    $fragmentos[ '.apg-free-shipping-aviso-checkout' ] = apg_free_shipping_caja_aviso_checkout();

    return $fragmentos;
}
add_filter( 'woocommerce_update_order_review_fragments', 'apg_free_shipping_fragmento_checkout' );

/**
 * Publica el aviso en la respuesta del carrito de la Store API, que es de donde leen los bloques
 * de carrito y de pago. Así se recalcula con cada cambio del carrito sin peticiones propias.
 *
 * @return void
 */
function apg_free_shipping_registra_datos_store_api() {
    if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) || ! class_exists( '\Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema' ) ) {
        return;
    }

    woocommerce_store_api_register_endpoint_data(
        [
            'endpoint'        => \Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema::IDENTIFIER,
            'namespace'       => 'apg_free_shipping',
            'data_callback'   => function() {
                return [ 'aviso' => apg_free_shipping_dame_aviso() ];
            },
            'schema_callback' => function() {
                return [
                    'aviso' => [
                        'description' => __( 'Notice with the amount left to get free shipping.', 'woocommerce-apg-free-postcodestatecountry-shipping' ),
                        'type'        => 'string',
                        'context'     => [ 'view', 'edit' ],
                        'readonly'    => true,
                    ],
                ];
            },
            'schema_type'     => ARRAY_A,
        ]
    );
}
add_action( 'woocommerce_blocks_loaded', 'apg_free_shipping_registra_datos_store_api' );

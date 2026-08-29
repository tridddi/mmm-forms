<?php
/**
 * Plugin Name:       MMM · Forms API
 * Description:        Endpoint REST headless multi-form para el front estático (Astro). Cada form se define en un registry (título + campos con reglas); la validación server-side es genérica (dirigida por ese registry). Verifica Cloudflare Turnstile, honeypot, rate-limit por IP, guarda el lead (CPT `mmm_lead`) y notifica por email. CORS con allowlist. El front estático NO puede "autenticarse" como servidor — la seguridad real es Turnstile + revalidación + rate-limit, no el Origin (spoofable).
 * Version:            2.0.0
 * Author:             MMM
 * Requires PHP:       8.0
 * ---------------------------------------------------------------------------
 * CONFIG (definir en wp-config.php):
 *   define('MMM_TURNSTILE_SECRET', 'xxxxx');   // secret de Cloudflare Turnstile (si vacío → se OMITE la verificación, solo dev)
 *   define('MMM_LEAD_RECIPIENT', 'leads@dominio.com'); // opcional; default = admin_email
 *
 * Endpoint:  POST  {site}/wp-json/mmm/v1/lead
 * Body JSON: { form:"<slug>", ...campos del form..., "cf-turnstile-response":"<token>", company:"" (honeypot) }
 * Respuesta: { ok:true } | { ok:false, errors:{campo:msg} } | { ok:false, message }
 *
 * Añadir un form nuevo = una entrada en mmm_forms_registry() (o vía el filtro
 * `mmm_forms_registry`). No hace falta tocar el handler ni la validación.
 * ---------------------------------------------------------------------------
 */

if (!defined('ABSPATH')) {
    exit;
}

const MMM_FORMS_NS = 'mmm/v1';

/**
 * Orígenes permitidos del front. Filtrable con `mmm_forms_allowed_origins`.
 * NOTA: el Origin es una barrera débil (spoofable con curl); la protección real
 * es Turnstile + revalidación. Esto solo frena el abuso casual desde navegador.
 */
function mmm_forms_allowed_origins(): array {
    return apply_filters('mmm_forms_allowed_origins', [
        'http://localhost:4321',
        'http://127.0.0.1:4321',
        // TODO: añadir el dominio de producción del front, p.ej.:
        // 'https://mmmpr.com',
    ]);
}

/* ============================================================
 * CPT para guardar los leads (visible en el admin)
 * ============================================================ */
add_action('init', function () {
    register_post_type('mmm_lead', [
        'labels' => [
            'name'          => 'Leads',
            'singular_name' => 'Lead',
            'menu_name'     => 'Leads',
        ],
        'public'        => false,
        'show_ui'       => true,
        'show_in_menu'  => true,
        'menu_icon'     => 'dashicons-email',
        'menu_position' => 26,
        'supports'      => ['title'],
        'capability_type' => 'post',
    ]);
});

/* ============================================================
 * Admin: columnas del listado + meta box con el detalle del envío
 * ============================================================ */
add_filter('manage_mmm_lead_posts_columns', function ($cols) {
    return [
        'cb'        => $cols['cb'] ?? '<input type="checkbox" />',
        'title'     => 'Lead',
        'mmm_formc' => 'Formulario',
        'mmm_pagec' => 'Página',
        'date'      => $cols['date'] ?? 'Fecha',
    ];
});

add_action('manage_mmm_lead_posts_custom_column', function ($col, $post_id) {
    if ($col === 'mmm_formc') {
        echo esc_html(get_post_meta($post_id, 'mmm_form_title', true) ?: get_post_meta($post_id, 'mmm_form', true) ?: '—');
    } elseif ($col === 'mmm_pagec') {
        $url = get_post_meta($post_id, 'mmm_source_url', true);
        $t   = get_post_meta($post_id, 'mmm_source_title', true);
        if ($url) {
            printf('<a href="%s" target="_blank" rel="noopener">%s</a>', esc_url($url), esc_html($t ?: $url));
        } else {
            echo '—';
        }
    }
}, 10, 2);

add_action('add_meta_boxes', function () {
    add_meta_box('mmm_lead_detail', 'Detalle del envío', 'mmm_forms_render_detail_box', 'mmm_lead', 'normal', 'high');
});

function mmm_forms_render_detail_box($post) {
    $fields    = get_post_meta($post->ID, 'mmm_fields', true);
    $formTitle = get_post_meta($post->ID, 'mmm_form_title', true) ?: get_post_meta($post->ID, 'mmm_form', true);
    $url       = get_post_meta($post->ID, 'mmm_source_url', true);
    $pt        = get_post_meta($post->ID, 'mmm_source_title', true);
    $ip        = get_post_meta($post->ID, 'mmm_ip', true);

    echo '<table class="widefat striped"><tbody>';
    printf('<tr><th style="width:220px">Formulario</th><td>%s</td></tr>', esc_html($formTitle ?: '—'));
    if ($url) {
        printf('<tr><th>Página</th><td><a href="%s" target="_blank" rel="noopener">%s</a></td></tr>',
            esc_url($url), esc_html($pt ?: $url));
    }
    if (is_array($fields)) {
        foreach ($fields as $f) {
            $val = (isset($f['value']) && $f['value'] !== '') ? $f['value'] : '—';
            printf('<tr><th>%s</th><td>%s</td></tr>', esc_html($f['label'] ?? ''), nl2br(esc_html($val)));
        }
    }
    printf('<tr><th>Fecha</th><td>%s</td></tr>', esc_html(get_the_date('Y-m-d H:i', $post)));
    if ($ip) {
        printf('<tr><th>IP</th><td>%s</td></tr>', esc_html($ip));
    }
    echo '</tbody></table>';
}

/* ============================================================
 * CORS — responder solo a los orígenes permitidos (incl. preflight)
 * ============================================================ */
add_action('rest_api_init', function () {
    remove_filter('rest_pre_serve_request', 'rest_send_cors_headers');
    add_filter('rest_pre_serve_request', function ($served) {
        $origin = get_http_origin();
        if ($origin && in_array($origin, mmm_forms_allowed_origins(), true)) {
            header('Access-Control-Allow-Origin: ' . $origin);
            header('Access-Control-Allow-Methods: POST, OPTIONS');
            header('Access-Control-Allow-Headers: Content-Type');
            header('Vary: Origin');
        }
        return $served;
    });
}, 15);

/* ============================================================
 * Ruta REST
 * ============================================================ */
add_action('rest_api_init', function () {
    register_rest_route(MMM_FORMS_NS, '/lead', [
        'methods'             => 'POST',
        'callback'            => 'mmm_forms_handle_lead',
        'permission_callback' => 'mmm_forms_permission',
    ]);
});

/** Gate de origen (primer filtro; NO es la seguridad real). */
function mmm_forms_permission(WP_REST_Request $req) {
    $origin = get_http_origin();
    // Si viene Origin y no está en la allowlist → 403. Sin Origin (curl/server) se
    // deja pasar: igual lo frenan Turnstile + validación.
    if ($origin && !in_array($origin, mmm_forms_allowed_origins(), true)) {
        return new WP_Error('mmm_forbidden_origin', 'Origin not allowed.', ['status' => 403]);
    }
    return true;
}

/* ============================================================
 * Handler principal
 * ============================================================ */
function mmm_forms_handle_lead(WP_REST_Request $req) {
    $p = $req->get_json_params();
    if (!is_array($p)) {
        $p = $req->get_body_params();
    }

    // 1) Honeypot: si el campo oculto viene lleno → bot. Fingimos éxito.
    if (!empty($p['company'])) {
        return new WP_REST_Response(['ok' => true], 200);
    }

    // 2) Rate-limit por IP. El contador NO se incrementa aqui: solo los envios
    //    que superan validacion cuentan (paso 4b). Asi un usuario que se
    //    equivoca al escribir no se autobloquea. El freno anti-bot real es
    //    Turnstile; esto solo acota el abuso.
    //    Ojo: es por IP, no por persona — detras de NAT o CDN varios usuarios
    //    comparten contador. Ajustable con el filtro `mmm_forms_rate_limit`.
    $ip = mmm_forms_client_ip();
    $rl_key = 'mmm_rl_' . md5($ip);
    $rl_max = (int) apply_filters('mmm_forms_rate_limit', 20);
    $count = (int) get_transient($rl_key);
    if ($count >= $rl_max) {
        return new WP_REST_Response(
            ['ok' => false, 'message' => 'Demasiados intentos. Intenta más tarde.'],
            429
        );
    }

    // 3) Turnstile (anti-bot real).
    if (!mmm_forms_verify_turnstile($p['cf-turnstile-response'] ?? '', $ip)) {
        return new WP_REST_Response(
            ['ok' => false, 'message' => 'Verificación anti-bot fallida. Recarga e intenta de nuevo.'],
            400
        );
    }

    // 4) Revalidación server-side (dirigida por el registry del form).
    $formSlug = isset($p['form']) && is_string($p['form'])
        ? sanitize_key($p['form'])
        : 'request-orientation'; // compat: envíos antiguos sin `form`.

    [$fields, $errors, $def] = mmm_forms_validate($formSlug, $p);
    if ($def === null) {
        return new WP_REST_Response(['ok' => false, 'message' => 'Formulario no reconocido.'], 400);
    }
    if ($errors) {
        return new WP_REST_Response(['ok' => false, 'errors' => $errors], 422);
    }

    // 4b) Envio valido: ahora si cuenta para el rate-limit.
    set_transient($rl_key, $count + 1, 10 * MINUTE_IN_SECONDS);

    // 5) Persistir + notificar + hook extensible (CRM).
    $page = esc_url_raw((string) ($p['page'] ?? ''));
    if ($page === '') {
        $ref = $req->get_header('referer');
        if ($ref) { $page = esc_url_raw($ref); }
    }
    $pageTitle = sanitize_text_field((string) ($p['pageTitle'] ?? ''));

    $lead_id = mmm_forms_store_lead($formSlug, $fields, $def, $page, $pageTitle);
    mmm_forms_notify($formSlug, $fields, $def, $lead_id, $page, $pageTitle);

    /**
     * Punto de extensión para empujar el lead a un CRM u otro sistema.
     *   add_action('mmm_lead_received', function($formSlug, $fields, $lead_id) { ... }, 10, 3);
     */
    do_action('mmm_lead_received', $formSlug, $fields, $lead_id);

    return new WP_REST_Response(['ok' => true], 200);
}

/* ============================================================
 * Turnstile
 * ============================================================ */
function mmm_forms_verify_turnstile(string $token, string $ip): bool {
    $secret = defined('MMM_TURNSTILE_SECRET') ? MMM_TURNSTILE_SECRET : '';

    // Sin secret configurado → se OMITE (solo para dev local). Avisa en el log.
    if ($secret === '') {
        error_log('[mmm-forms] MMM_TURNSTILE_SECRET no configurado — verificación Turnstile OMITIDA.');
        return true;
    }
    if ($token === '') {
        return false;
    }

    $resp = wp_remote_post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
        'timeout' => 10,
        'body'    => [
            'secret'   => $secret,
            'response' => $token,
            'remoteip' => $ip,
        ],
    ]);
    if (is_wp_error($resp)) {
        error_log('[mmm-forms] Turnstile siteverify error: ' . $resp->get_error_message());
        return false;
    }

    $body = json_decode(wp_remote_retrieve_body($resp), true);
    return !empty($body['success']);
}

/* ============================================================
 * Registry de forms — un form = su título + sus campos con reglas.
 * Para añadir un form nuevo, agrega una entrada aquí (o vía el filtro).
 * Tipos: text | textarea | email | phone | choice | checkbox.
 * Reglas: required, min, max, options, required_if:[campo=>valor].
 * ============================================================ */
function mmm_forms_registry(): array {
    return apply_filters('mmm_forms_registry', [
        'revista-bienestar' => [
            'title'  => 'Suscripción Revista Bienestar',
            'fields' => [
                'name'   => ['label' => 'Nombre completo',    'type' => 'text',        'required' => true, 'min' => 2],
                'email'  => ['label' => 'Correo electrónico', 'type' => 'email',       'required' => true],
                'age'    => ['label' => 'Edad',               'type' => 'text',        'required' => true],
                'member' => ['label' => '¿Eres afiliado?',    'type' => 'choice',      'required' => true, 'options' => ['si', 'no']],
                'topics' => ['label' => 'Temas de interés',   'type' => 'multichoice', 'required' => false, 'options' => ['cocina', 'ejercicios', 'beneficios', 'tecnologia', 'salud', 'entretenimiento', 'nutricion', 'finanzas']],
            ],
        ],
        'request-orientation' => [
            'title'  => 'Solicitud de orientación',
            'fields' => [
                'name'                 => ['label' => 'Nombre del beneficiario', 'type' => 'text',     'required' => true, 'min' => 2],
                'legal-representation' => ['label' => 'Representante legal',      'type' => 'choice',   'required' => true, 'options' => ['yes', 'no']],
                'legal-rep-name'       => ['label' => 'Nombre del rep. legal',   'type' => 'text',     'required_if' => ['legal-representation' => 'yes'], 'min' => 2],
                'phone'                => ['label' => 'Teléfono',                'type' => 'phone',    'required' => true],
                'email'                => ['label' => 'Correo electrónico',       'type' => 'email',    'required' => true],
                'address'              => ['label' => 'Dirección física',         'type' => 'text',     'required' => true, 'min' => 5],
                'consent'              => ['label' => 'Consentimiento',           'type' => 'checkbox', 'required' => true],
                // Lo rellena el front al pulsar "Conoce más" en una tarjeta de plan.
                'plan'                 => ['label' => 'Plan de interés',      'type' => 'text',     'required' => false],
            ],
        ],
        'contact-form' => [
            'title'  => 'Contact Form',
            'fields' => [
                'name'             => ['label' => 'Nombre completo',     'type' => 'text',     'required' => true, 'min' => 2],
                'phone'            => ['label' => 'Teléfono',            'type' => 'phone',    'required' => true],
                'town'             => ['label' => 'Pueblo',              'type' => 'text',     'required' => true],
                'medical-coverage' => ['label' => 'Cubierta',            'type' => 'text',     'required' => true],
                'information'      => ['label' => 'Motivo de consulta',  'type' => 'text',     'required' => true],
                'message'          => ['label' => 'Mensaje',             'type' => 'textarea', 'required' => true, 'max' => 235],
                'consent'          => ['label' => 'Consentimiento',      'type' => 'checkbox', 'required' => false],
            ],
        ],
        'materials-request' => [
            'title'  => 'Formulario de Solicitud',
            'fields' => [
                'name'      => ['label' => 'Nombre completo',              'type' => 'text',  'required' => true, 'min' => 2],
                'phone'     => ['label' => 'Teléfono',                     'type' => 'phone', 'required' => true],
                'email'     => ['label' => 'Correo electrónico',           'type' => 'email', 'required' => true],
                'plan-id'   => ['label' => 'Número de identificación del plan', 'type' => 'text', 'required' => false],
                'address'   => ['label' => 'Dirección de envío',           'type' => 'text',  'required' => true, 'min' => 5],
                'address-2' => ['label' => 'Dirección de envío 2',         'type' => 'text',  'required' => false],
                'town'      => ['label' => 'Pueblo',                       'type' => 'text',  'required' => true],
                'zip'       => ['label' => 'Código postal',               'type' => 'text',  'required' => false],
                'coverage'  => ['label' => 'Cubierta',                     'type' => 'text',  'required' => true],
                'documents' => ['label' => 'Documentos solicitados',       'type' => 'text',  'required' => true],
            ],
        ],
        'appointment' => [
            'title'  => 'Cita / Orientación',
            'fields' => [
                'name'     => ['label' => 'Nombre',             'type' => 'text',  'required' => true, 'min' => 2],
                'lastname' => ['label' => 'Apellidos',          'type' => 'text',  'required' => true, 'min' => 2],
                'email'    => ['label' => 'Correo electrónico', 'type' => 'email', 'required' => true],
                'phone'    => ['label' => 'Número de teléfono', 'type' => 'phone', 'required' => true],
                'town'     => ['label' => 'Pueblo en que reside', 'type' => 'text', 'required' => true],
            ],
        ],
        'medicare' => [
            'title'  => 'Interés en Medicare Advantage (Parte C)',
            'fields' => [
                'name'    => ['label' => 'Nombre completo',      'type' => 'text',     'required' => true, 'min' => 2],
                'email'   => ['label' => 'Correo electrónico',   'type' => 'email',    'required' => true],
                'phone'   => ['label' => 'Número de celular',    'type' => 'phone',    'required' => true],
                'message' => ['label' => 'Preguntas y/o dudas',  'type' => 'textarea', 'required' => true],
            ],
        ],
    ]);
}

/* ============================================================
 * Validación / sanitización genérica (dirigida por el registry).
 * Devuelve [ $fields, $errors, $def ] donde $fields es una lista
 * ordenada de ['name','label','value'] (value ya en formato display).
 * ============================================================ */
function mmm_forms_validate(string $formSlug, array $p): array {
    $registry = mmm_forms_registry();
    if (!isset($registry[$formSlug])) {
        return [[], ['form' => 'Formulario no reconocido.'], null];
    }

    $def    = $registry[$formSlug];
    $errors = [];
    $fields = [];

    foreach ($def['fields'] as $name => $rule) {
        $raw   = $p[$name] ?? null;
        $type  = $rule['type'] ?? 'text';
        $label = $rule['label'] ?? $name;

        // requerido (+ requerido condicional)
        $required = !empty($rule['required']);
        if (!empty($rule['required_if'])) {
            foreach ($rule['required_if'] as $depName => $depVal) {
                if (($p[$depName] ?? null) === $depVal) {
                    $required = true;
                }
            }
        }

        $display = '';

        switch ($type) {
            case 'checkbox':
                $val = filter_var($raw, FILTER_VALIDATE_BOOLEAN);
                if ($required && !$val) {
                    $errors[$name] = 'Debe marcar esta casilla.';
                }
                $display = $val ? 'Sí' : 'No';
                break;

            case 'email':
                $val = sanitize_email((string) ($raw ?? ''));
                if (($required && $val === '') || ($val !== '' && !is_email($val))) {
                    $errors[$name] = 'Ingrese un correo electrónico válido.';
                }
                $display = $val;
                break;

            case 'phone':
                $val = sanitize_text_field((string) ($raw ?? ''));
                if ($required && $val === '') {
                    $errors[$name] = sprintf('%s es requerido.', $label);
                } elseif ($val !== '' && !preg_match('/^[0-9()+\-\s]+$/', $val)) {
                    $errors[$name] = 'Ingrese un teléfono válido.';
                }
                $display = $val;
                break;

            case 'multichoice':
                $arr = is_array($raw) ? $raw : ($raw !== null && $raw !== '' ? [$raw] : []);
                $arr = array_map(fn($v) => sanitize_text_field((string) $v), $arr);
                if (!empty($rule['options'])) {
                    $arr = array_values(array_filter($arr, fn($v) => in_array($v, $rule['options'], true)));
                }
                if ($required && empty($arr)) {
                    $errors[$name] = sprintf('%s es requerido.', $label);
                }
                $display = implode(', ', $arr);
                break;

            case 'textarea':
            case 'text':
            case 'choice':
            default:
                $val = $type === 'textarea'
                    ? sanitize_textarea_field((string) ($raw ?? ''))
                    : sanitize_text_field((string) ($raw ?? ''));
                $len = mb_strlen(trim($val));
                $min = $rule['min'] ?? 1;

                if ($required && $len < $min) {
                    $errors[$name] = sprintf('%s es requerido.', $label);
                } elseif (!empty($rule['max']) && mb_strlen($val) > $rule['max']) {
                    $errors[$name] = sprintf('Máximo %d caracteres.', $rule['max']);
                } elseif (!empty($rule['options']) && $val !== '' && !in_array($val, $rule['options'], true)) {
                    $errors[$name] = 'Opción inválida.';
                }
                $display = $val;
                break;
        }

        $fields[] = ['name' => $name, 'label' => $label, 'value' => $display];
    }

    return [$fields, $errors, $def];
}

/* ============================================================
 * Persistencia + notificación
 * ============================================================ */
/* ============================================================
 * Destinatarios por formulario (editable en el admin)
 * Leads → Destinatarios. Cada form puede tener su(s) correo(s); si está vacío
 * usa el default (MMM_LEAD_RECIPIENT o admin_email).
 * ============================================================ */
function mmm_forms_recipient(string $slug): string {
    $map = get_option('mmm_forms_recipients', []);
    $to  = (is_array($map) && !empty($map[$slug])) ? trim($map[$slug]) : '';
    if ($to === '') {
        $to = defined('MMM_LEAD_RECIPIENT') ? MMM_LEAD_RECIPIENT : get_option('admin_email');
    }
    return $to;
}

add_action('admin_menu', function () {
    add_submenu_page(
        'edit.php?post_type=mmm_lead',
        'Destinatarios de formularios',
        'Destinatarios',
        'manage_options',
        'mmm-forms-recipients',
        'mmm_forms_recipients_page'
    );
});

function mmm_forms_recipients_page() {
    if (!current_user_can('manage_options')) {
        return;
    }
    $map = get_option('mmm_forms_recipients', []);
    if (!is_array($map)) {
        $map = [];
    }

    if (isset($_POST['mmm_forms_recipients_nonce'])
        && wp_verify_nonce(sanitize_text_field($_POST['mmm_forms_recipients_nonce']), 'mmm_forms_recipients')) {
        $new = [];
        foreach ((array) ($_POST['recipient'] ?? []) as $slug => $val) {
            $slug   = sanitize_key($slug);
            $emails = array_filter(array_map('sanitize_email', array_map('trim', explode(',', (string) $val))));
            if ($emails) {
                $new[$slug] = implode(', ', $emails);
            }
        }
        update_option('mmm_forms_recipients', $new);
        $map = $new;
        echo '<div class="notice notice-success is-dismissible"><p>Destinatarios guardados.</p></div>';
    }

    $default = defined('MMM_LEAD_RECIPIENT') ? MMM_LEAD_RECIPIENT : get_option('admin_email');
    $forms   = mmm_forms_registry();

    echo '<div class="wrap"><h1>Destinatarios de formularios</h1>';
    echo '<p>Correo al que llega cada Lead por email (además de guardarse en <strong>Leads</strong>). '
        . 'Podés poner varios separados por coma. Vacío = default: <code>' . esc_html($default) . '</code>.</p>';
    echo '<form method="post">';
    wp_nonce_field('mmm_forms_recipients', 'mmm_forms_recipients_nonce');
    echo '<table class="form-table"><tbody>';
    foreach ($forms as $slug => $def) {
        printf(
            '<tr><th scope="row"><label for="rcp_%1$s">%2$s</label><br><code style="font-weight:normal">%1$s</code></th>'
            . '<td><input type="text" id="rcp_%1$s" name="recipient[%1$s]" value="%3$s" class="regular-text" placeholder="%4$s"></td></tr>',
            esc_attr($slug),
            esc_html($def['title'] ?? $slug),
            esc_attr($map[$slug] ?? ''),
            esc_attr($default)
        );
    }
    echo '</tbody></table>';
    submit_button('Guardar destinatarios');
    echo '</form></div>';
}

function mmm_forms_store_lead(string $formSlug, array $fields, array $def, string $page = '', string $pageTitle = ''): int {
    $byName = [];
    foreach ($fields as $f) {
        $byName[$f['name']] = $f['value'];
    }
    // Título: "<form> — <persona>" (best-effort: name / fname lname / email).
    $who = $byName['name']
        ?? trim(($byName['fname'] ?? '') . ' ' . ($byName['lname'] ?? ''));
    if ($who === '') {
        $who = $byName['email'] ?? 'Sin nombre';
    }
    $title = trim(sprintf('%s — %s', $def['title'], $who));

    $id = wp_insert_post([
        'post_type'   => 'mmm_lead',
        'post_status' => 'private',
        'post_title'  => $title,
    ], true);

    if (is_wp_error($id)) {
        error_log('[mmm-forms] wp_insert_post error: ' . $id->get_error_message());
        return 0;
    }

    update_post_meta($id, 'mmm_form', $formSlug);
    update_post_meta($id, 'mmm_form_title', $def['title']);
    update_post_meta($id, 'mmm_fields', $fields); // snapshot ordenado (name/label/value)
    foreach ($fields as $f) {
        update_post_meta($id, 'mmm_' . $f['name'], $f['value']);
    }
    if ($page !== '')      { update_post_meta($id, 'mmm_source_url', $page); }
    if ($pageTitle !== '') { update_post_meta($id, 'mmm_source_title', $pageTitle); }
    update_post_meta($id, 'mmm_ip', mmm_forms_client_ip());

    return (int) $id;
}

function mmm_forms_notify(string $formSlug, array $fields, array $def, int $lead_id, string $page = '', string $pageTitle = ''): void {
    $to = mmm_forms_recipient($formSlug);
    $subject = 'Nuevo envío — ' . $def['title'];

    $lines = [];
    foreach ($fields as $f) {
        $lines[] = $f['label'] . ': ' . ($f['value'] !== '' ? $f['value'] : '—');
    }
    if ($page !== '') {
        $lines[] = '';
        $lines[] = 'Página: ' . ($pageTitle !== '' ? $pageTitle . ' — ' : '') . $page;
    }
    wp_mail($to, $subject, implode("\n", $lines));
}

/* ============================================================
 * Utilidad: IP del cliente
 * ============================================================ */
function mmm_forms_client_ip(): string {
    foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR'] as $k) {
        if (!empty($_SERVER[$k])) {
            $ip = trim(explode(',', $_SERVER[$k])[0]);
            if (filter_var($ip, FILTER_VALIDATE_IP)) {
                return $ip;
            }
        }
    }
    return '0.0.0.0';
}

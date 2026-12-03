<?php
/**
 * Plugin Name: Wanna Go · Panel
 * Description: Panel para editar wannago.com.co (textos, fotos, viajes, destinos y blog) y publicar los cambios. WordPress solo guarda el contenido: la web la arma GitHub y la sube a Hostinger.
 * Version: 1.0.2
 * Requires PHP: 7.4
 * Author: Wanna Go Colombia
 */

// Contenido: una opción por tabla (wg_tabla_<tabla>) con las filas en JSON, igual que las tablas de Supabase.
// Fotos: wp-content/uploads/wannago/. API: /wp-json/wannago/v1/. La construcción del sitio lee
// /wp-json/wannago/v1/contenido (público: es lo mismo que ya se ve en la web).

defined('ABSPATH') || exit;

const WG_VERSION = '1.0.2';
const WG_TABLAS = ['paginas', 'temporadas', 'cuadros', 'destinos', 'blog', 'publicaciones', 'solicitudes'];
const WG_EDITABLES = ['paginas', 'temporadas', 'destinos', 'blog'];
const WG_PERMISO = 'edit_pages'; // editores y administradores

function wg_clave($tabla) { return in_array($tabla, ['destinos', 'blog'], true) ? 'url' : 'id'; }

function wg_leer($tabla) {
	$filas = json_decode((string) get_option('wg_tabla_' . $tabla, '[]'));
	return is_array($filas) ? $filas : [];
}

function wg_escribir($tabla, $filas) {
	update_option('wg_tabla_' . $tabla, wp_json_encode(array_values($filas), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), false);
}

// Cuerpo JSON como objetos (no arreglos asociativos), para no convertir {} en []
function wg_cuerpo(WP_REST_Request $req) {
	$datos = json_decode($req->get_body());
	return is_object($datos) ? $datos : new stdClass();
}

function wg_fotos_dir() {
	$u = wp_upload_dir();
	return ['dir' => $u['basedir'] . '/wannago/', 'url' => $u['baseurl'] . '/wannago/'];
}

// ---------- mantenimiento: que funcione solo por años ----------

// Actualizaciones automáticas de WordPress (también las versiones grandes), plugins, temas y traducciones
add_filter('allow_major_auto_core_updates', '__return_true');
add_filter('auto_update_plugin', '__return_true');
add_filter('auto_update_theme', '__return_true');
add_filter('auto_update_translation', '__return_true');

// Este WordPress solo es el panel: fuera de Google, y quien entre a la portada va a la web real
add_filter('wp_robots', 'wp_robots_no_robots');
add_action('template_redirect', function () {
	if (!is_admin() && !wp_doing_ajax() && !(defined('REST_REQUEST') && REST_REQUEST)) {
		wp_redirect(get_option('wg_sitio', 'https://wannago.com.co/'), 302);
		exit;
	}
});

// ---------- contenido inicial: al activar, si está vacío, carga semilla.json (el contenido actual del sitio) ----------

register_activation_hook(__FILE__, function () {
	wp_mkdir_p(wg_fotos_dir()['dir']);
	if (get_option('wg_tabla_paginas') !== false) return;
	$semilla = json_decode((string) @file_get_contents(__DIR__ . '/semilla.json'));
	foreach (WG_TABLAS as $t) wg_escribir($t, $semilla->$t ?? []);
});

// ---------- API ----------

add_action('rest_api_init', function () {
	$editor = function () { return current_user_can(WG_PERMISO); };
	$tabla = '(?P<t>' . implode('|', WG_TABLAS) . ')';

	register_rest_route('wannago/v1', '/tabla/' . $tabla, [
		['methods' => 'GET', 'permission_callback' => $editor, 'callback' => function ($req) {
			return wg_leer($req['t']);
		}],
		['methods' => 'POST', 'permission_callback' => $editor, 'callback' => 'wg_guardar'],
	]);
	register_rest_route('wannago/v1', '/tabla/' . $tabla . '/borrar', [
		'methods' => 'POST', 'permission_callback' => $editor, 'callback' => 'wg_borrar',
	]);
	register_rest_route('wannago/v1', '/cuadros', [
		'methods' => 'POST', 'permission_callback' => $editor, 'callback' => function ($req) {
			$lista = wg_cuerpo($req)->lista ?? [];
			$destinos = array_column(wg_leer('destinos'), 'url');
			$filas = [];
			foreach ((array) $lista as $i => $c) {
				if (!in_array($c->destino ?? '', $destinos, true)) return new WP_Error('wg', 'Destino desconocido: ' . ($c->destino ?? ''), ['status' => 400]);
				$filas[] = ['id' => wp_generate_uuid4(), 'orden' => $i + 1, 'destino' => $c->destino, 'aviso' => $c->aviso ?? null];
			}
			wg_escribir('cuadros', $filas);
			return ['ok' => true];
		},
	]);
	register_rest_route('wannago/v1', '/foto', [
		'methods' => 'POST', 'permission_callback' => $editor, 'callback' => 'wg_subir_foto',
	]);
	register_rest_route('wannago/v1', '/publicar', [
		'methods' => 'POST', 'permission_callback' => $editor, 'callback' => 'wg_publicar',
	]);
	register_rest_route('wannago/v1', '/contenido', [
		'methods' => 'GET', 'permission_callback' => '__return_true', 'callback' => 'wg_contenido',
	]);
});

function wg_guardar(WP_REST_Request $req) {
	$t = $req['t'];
	if (!in_array($t, WG_EDITABLES, true)) return new WP_Error('wg', 'Esta sección no se edita así.', ['status' => 400]);
	$cuerpo = wg_cuerpo($req);
	$k = wg_clave($t);
	$filas = wg_leer($t);
	$indice = array_flip(array_map(function ($f) use ($k) { return $f->$k ?? ''; }, $filas));
	foreach ((array) ($cuerpo->filas ?? []) as $f) {
		if (!is_object($f)) return new WP_Error('wg', 'Datos inválidos.', ['status' => 400]);
		if (empty($f->$k)) {
			if ($k === 'url') return new WP_Error('wg', 'Falta la dirección (url).', ['status' => 400]);
			$f->id = wp_generate_uuid4();
		}
		if (!preg_match('/^[a-z0-9-]+$/', (string) $f->$k)) return new WP_Error('wg', 'La dirección solo admite minúsculas, números y guiones.', ['status' => 400]);
		$f->actualizado = gmdate('c');
		if (isset($indice[$f->$k])) {
			if (!empty($cuerpo->nuevo)) return new WP_Error('wg', 'Ya existe un registro con esa dirección (url).', ['status' => 409]);
			$filas[$indice[$f->$k]] = (object) array_merge((array) $filas[$indice[$f->$k]], (array) $f);
		} else {
			$indice[$f->$k] = count($filas);
			$filas[] = $f;
		}
	}
	wg_escribir($t, $filas);
	return ['ok' => true];
}

function wg_borrar(WP_REST_Request $req) {
	$t = $req['t'];
	$c = wg_cuerpo($req);
	if (!in_array($t, ['temporadas', 'destinos', 'blog'], true) || ($c->col ?? '') !== wg_clave($t)) return new WP_Error('wg', 'No se puede borrar aquí.', ['status' => 400]);
	$k = $c->col;
	$val = (string) ($c->val ?? '');
	wg_escribir($t, array_filter(wg_leer($t), function ($f) use ($k, $val) { return ($f->$k ?? '') !== $val; }));
	if ($t === 'destinos') wg_escribir('cuadros', array_filter(wg_leer('cuadros'), function ($f) use ($val) { return $f->destino !== $val; }));
	return ['ok' => true];
}

function wg_subir_foto(WP_REST_Request $req) {
	$f = $req->get_file_params()['foto'] ?? null;
	if (!$f || $f['error'] !== UPLOAD_ERR_OK) return new WP_Error('wg', 'No llegó la foto.', ['status' => 400]);
	if ($f['size'] > 15 * 1024 * 1024) return new WP_Error('wg', 'La foto pesa más de 15 MB.', ['status' => 400]);
	$tipo = wp_check_filetype_and_ext($f['tmp_name'], $f['name'], ['jpg|jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp']);
	if (!$tipo['ext']) return new WP_Error('wg', 'Solo se aceptan fotos JPG, PNG o WebP.', ['status' => 400]);
	$base = preg_replace('/[^a-z0-9]+/', '-', strtolower(remove_accents(pathinfo($f['name'], PATHINFO_FILENAME))));
	$base = trim($base, '-') ?: 'foto';
	$d = wg_fotos_dir();
	wp_mkdir_p($d['dir']);
	$nombre = $base . '.' . $tipo['ext'];
	if (file_exists($d['dir'] . $nombre)) $nombre = $base . '-' . base_convert((string) time(), 10, 36) . '.' . $tipo['ext'];
	if (!move_uploaded_file($f['tmp_name'], $d['dir'] . $nombre)) return new WP_Error('wg', 'No se pudo guardar la foto.', ['status' => 500]);
	return ['nombre' => $nombre];
}

function wg_publicar() {
	$usuario = wp_get_current_user()->user_email;
	$token = get_option('wg_github_token');
	$repo = get_option('wg_github_repo', 'feliperpovera/wannago');
	if (!$token) return new WP_Error('wg', 'Falta el token de GitHub: Wanna Go → Conexión.', ['status' => 500]);
	$r = wp_remote_post("https://api.github.com/repos/$repo/dispatches", [
		'timeout' => 20,
		'headers' => ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/vnd.github+json', 'User-Agent' => 'wannago-panel', 'Content-Type' => 'application/json'],
		'body' => wp_json_encode(['event_type' => 'publicar', 'client_payload' => ['por' => $usuario]]),
	]);
	$codigo = is_wp_error($r) ? 0 : wp_remote_retrieve_response_code($r);
	$ok = $codigo >= 200 && $codigo < 300;
	$log = wg_leer('publicaciones');
	array_unshift($log, ['pedido' => gmdate('c'), 'por' => $usuario, 'estado' => $ok ? 'enviada' : "error $codigo"]);
	wg_escribir('publicaciones', array_slice($log, 0, 100));
	return $ok ? ['ok' => true] : new WP_Error('wg', "GitHub respondió $codigo", ['status' => 502]);
}

// Lo que la construcción del sitio necesita: lo mismo que se publica en la web
function wg_contenido() {
	$por = function ($campo, $desc = false) {
		return function ($a, $b) use ($campo, $desc) { return ($desc ? -1 : 1) * strcmp((string) ($a->$campo ?? ''), (string) ($b->$campo ?? '')); };
	};
	$num = function ($a, $b) { return ($a->orden ?? 99) <=> ($b->orden ?? 99); };
	$temporadas = wg_leer('temporadas'); usort($temporadas, $num);
	$cuadros = wg_leer('cuadros'); usort($cuadros, $num);
	$destinos = array_values(array_filter(wg_leer('destinos'), function ($d) { return !empty($d->publicado); })); usort($destinos, $num);
	$blog = array_values(array_filter(wg_leer('blog'), function ($e) { return !empty($e->publicado); })); usort($blog, $por('fecha', true));
	$respuesta = new WP_REST_Response([
		'paginas' => wg_leer('paginas'), 'temporadas' => $temporadas, 'cuadros' => $cuadros,
		'destinos' => $destinos, 'blog' => $blog, 'fotos' => wg_fotos_dir()['url'],
	]);
	$respuesta->header('Cache-Control', 'no-store');
	return $respuesta;
}

// ---------- pantallas ----------

add_action('admin_menu', function () {
	add_menu_page('Wanna Go', 'Wanna Go', WG_PERMISO, 'wannago', '__return_null', 'dashicons-palmtree', 2);
	add_submenu_page('wannago', 'Panel', 'Panel', WG_PERMISO, 'wannago', '__return_null');
	add_submenu_page('wannago', 'Conexión con GitHub', 'Conexión', 'manage_options', 'wannago-conexion', 'wg_pantalla_conexion');
});

// El panel ocupa toda la pantalla, con su propio diseño (el mismo de antes)
add_action('load-toplevel_page_wannago', function () {
	$p = plugins_url('panel/', __FILE__);
	$v = WG_VERSION . '-' . filemtime(__DIR__ . '/panel/panel.js');
	$cfg = [
		'rest' => esc_url_raw(rest_url('wannago/v1/')), 'nonce' => wp_create_nonce('wp_rest'),
		'usuario' => wp_get_current_user()->user_email, 'salir' => wp_logout_url(admin_url('admin.php?page=wannago')),
		'sitio' => get_option('wg_sitio', 'https://wannago.com.co/'), 'fotos' => wg_fotos_dir()['url'],
	];
	nocache_headers();
	header('Content-Type: text/html; charset=utf-8');
	?><!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Panel · Wanna Go</title>
<link rel="icon" href="<?php echo esc_url($p . 'logo.svg'); ?>">
<link rel="stylesheet" href="<?php echo esc_url($p . 'panel.css?v=' . $v); ?>">
</head>
<body>
<div id="app"></div>
<div id="toast" role="status" aria-live="polite"></div>
<script>window.WG_WP = <?php echo wp_json_encode($cfg); ?>;</script>
<script type="module" src="<?php echo esc_url($p . 'panel.js?v=' . $v); ?>"></script>
</body>
</html>
<?php
	exit;
});

// Las editoras entran directo al panel
add_filter('login_redirect', function ($a, $pedido, $usuario) {
	return !is_wp_error($usuario) && !$usuario->has_cap('manage_options') && $usuario->has_cap(WG_PERMISO) ? admin_url('admin.php?page=wannago') : $a;
}, 10, 3);

function wg_pantalla_conexion() {
	if (isset($_POST['wg_guardar']) && check_admin_referer('wg_conexion')) {
		$token = trim(sanitize_text_field(wp_unslash($_POST['wg_github_token'] ?? '')));
		if ($token !== '') update_option('wg_github_token', $token, false);
		update_option('wg_github_repo', sanitize_text_field(wp_unslash($_POST['wg_github_repo'] ?? '')), false);
		update_option('wg_sitio', esc_url_raw(wp_unslash($_POST['wg_sitio'] ?? '')), false);
		echo '<div class="notice notice-success"><p>Guardado.</p></div>';
	}
	$hay = (bool) get_option('wg_github_token');
	?>
	<div class="wrap">
		<h1>Conexión con GitHub</h1>
		<p>«Publicar cambios» le pide a GitHub que arme la web con lo guardado aquí y la suba a Hostinger.</p>
		<form method="post">
			<?php wp_nonce_field('wg_conexion'); ?>
			<table class="form-table">
				<tr><th><label for="wg_github_token">Token de GitHub</label></th>
					<td><input type="text" id="wg_github_token" name="wg_github_token" class="regular-text code" autocomplete="off" spellcheck="false" data-1p-ignore data-lpignore="true" placeholder="<?php echo $hay ? 'Guardado (escribe uno nuevo para cambiarlo)' : 'github_pat_…'; ?>">
					<p class="description">Token fine-grained de la cuenta <b>dueña del repositorio</b>, solo de ese repositorio, con permiso <b>Contents: Read and write</b>.<?php if ($hay) echo ' Guardado: termina en <code>' . esc_html(substr(get_option('wg_github_token'), -4)) . '</code>.'; ?></p></td></tr>
				<tr><th><label for="wg_github_repo">Repositorio</label></th>
					<td><input id="wg_github_repo" name="wg_github_repo" class="regular-text" value="<?php echo esc_attr(get_option('wg_github_repo', 'feliperpovera/wannago')); ?>"></td></tr>
				<tr><th><label for="wg_sitio">Dirección de la web</label></th>
					<td><input id="wg_sitio" name="wg_sitio" class="regular-text" value="<?php echo esc_attr(get_option('wg_sitio', 'https://wannago.com.co/')); ?>"></td></tr>
			</table>
			<p><button class="button button-primary" name="wg_guardar" value="1">Guardar</button></p>
		</form>
	</div>
	<?php
}

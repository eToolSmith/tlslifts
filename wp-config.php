<?php
# Database Configuration
define( 'DB_NAME', 'wp_tlsliftscom' );
define( 'DB_USER', 'tlsliftscom' );
define( 'DB_PASSWORD', 'GE3-zydSocNNJo6i6P0q' );
define( 'DB_HOST', '127.0.0.1:3306' );
define( 'DB_HOST_SLAVE', '127.0.0.1:3306' );
define('DB_CHARSET', 'utf8');
define('DB_COLLATE', 'utf8_unicode_ci');
$table_prefix = 'wp_';

# Security Salts, Keys, Etc
define('AUTH_KEY',         ']dOdAjrhp86!#~n2>$[f&,(S{af<J/k-F)]G-ZbhNNO8eFg4.D^b@[t+J K`H?=x');
define('SECURE_AUTH_KEY',  'hvUvsJf{b8sxdLB5VL==zSD=!J:kL(;!TWS}Vw7mX=B *6roL%2jnn,_e8{B13NO');
define('LOGGED_IN_KEY',    'nQ/4DM;Owz/=,Ad%m~a7CX7;4rk)]P<Cj1AEjb}zo?8UEJ5>/3{*?C9:grbBI:v|');
define('NONCE_KEY',        'OYg3d0zGD;VIkEBJ5s<`g=#?U#6i&4ba@OJ|n~Pi:QuX &f!5vPcD%ci45-+kZ0T');
define('AUTH_SALT',        'D^[sL=x!fd8`1RW$e] ?2`v:ra0DZg V!7#%?0[vhVSVz.;;J<4G2t,{.+(*nhA`');
define('SECURE_AUTH_SALT', '*JECzJ)=n{Wr0%?vK/`$:l-UoafbQo2#X`S.G9&zLc@$M*WM`4Gr3M[~sXNHY6e=');
define('LOGGED_IN_SALT',   'Rvx85VaQ>AB`FJ#B#X J{-p6U3m_e2`dYJxY1Gh^/cMc^W&O!`?+$0 ~X=iT]~+L');
define('NONCE_SALT',       '44UG>;<L;RPO!?~KZb]@TCz0b#Df+GQi>~{:-I{.1yO.?C9=v~l_c_O/hMob1uu|');


# Localized Language Stuff

define( 'WP_CACHE', TRUE );

define( 'WP_AUTO_UPDATE_CORE', false );

define( 'PWP_NAME', 'tlsliftscom' );

define( 'FS_METHOD', 'direct' );

define( 'FS_CHMOD_DIR', 0775 );

define( 'FS_CHMOD_FILE', 0664 );

define( 'WPE_APIKEY', 'dc6f43a426dd9be79c36c683d80155525ab44506' );

define( 'WPE_CLUSTER_ID', '405195' );

define( 'WPE_CLUSTER_TYPE', 'pod' );

define( 'WPE_ISP', true );

define( 'WPE_BPOD', false );

define( 'WPE_RO_FILESYSTEM', false );

define( 'WPE_LARGEFS_BUCKET', 'largefs.wpengine' );

define( 'WPE_SFTP_PORT', 2222 );

define( 'WPE_SFTP_ENDPOINT', '35.203.109.224' );

define( 'WPE_LBMASTER_IP', '' );

define( 'WPE_CDN_DISABLE_ALLOWED', true );

define( 'DISALLOW_FILE_MODS', FALSE );

define( 'DISALLOW_FILE_EDIT', FALSE );

define( 'DISABLE_WP_CRON', false );

define( 'WPE_FORCE_SSL_LOGIN', false );

define( 'FORCE_SSL_LOGIN', false );

/*SSLSTART*/ if ( isset($_SERVER['HTTP_X_WPE_SSL']) && $_SERVER['HTTP_X_WPE_SSL'] ) $_SERVER['HTTPS'] = 'on'; /*SSLEND*/

define( 'WPE_EXTERNAL_URL', false );

define( 'WP_POST_REVISIONS', 250 ); // Configured by WP Engine

define( 'WPE_WHITELABEL', 'wpengine' );

define( 'WP_TURN_OFF_ADMIN_BAR', false );

define( 'WPE_BETA_TESTER', false );

umask(0002);

$wpe_cdn_uris=array ( );

$wpe_no_cdn_uris=array ( );

$wpe_content_regexs=array ( );

$wpe_all_domains=array ( 0 => 'tlslifts.com', 1 => 'tlsliftscom.wpengine.com', 2 => 'tlsliftscom.wpenginepowered.com', 3 => 'www.tlslifts.com', );

$wpe_varnish_servers=array ( 0 => '127.0.0.1', );

$wpe_special_ips=array ( 0 => '34.152.52.11', 1 => 'pod-405195-utility.pod-405195.svc.cluster.local', );

$wpe_netdna_domains=array ( );

$wpe_netdna_domains_secure=array ( );

$wpe_netdna_push_domains=array ( );

$wpe_domain_mappings=array ( );

$memcached_servers=array ( 'default' =>  array ( 0 => 'unix:///tmp/memcached.sock', ), );

/*MEMCACHED_ENV_START*/ if (isset($_ENV['WPE_CACHE_HOST'])) $memcached_servers=array ( 'default' =>  array ( 0 => $_ENV['WPE_CACHE_HOST'], ), ); /*MEMCACHED_ENV_END*/
define('WPLANG','');

# WP Engine ID


# WP Engine Settings






# That's It. Pencils down
if ( !defined('ABSPATH') )
	define('ABSPATH', __DIR__ . '/');
require_once(ABSPATH . 'wp-settings.php');








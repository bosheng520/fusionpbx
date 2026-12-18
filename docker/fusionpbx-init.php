<?php
/*
	FusionPBX container initialisation.

	This script is executed by docker/docker-entrypoint.sh on every container
	start. It performs the same steps as the FusionPBX web installer, but
	without a browser:

	  1. writes /etc/fusionpbx/config.conf from the container environment,
	  2. waits for PostgreSQL,
	  3. creates or updates the database schema (core/upgrade/upgrade_schema.php),
	  4. creates the initial domain,
	  5. applies the application defaults, menus, groups and permissions
	     (core/upgrade/upgrade_domains.php),
	  6. creates the first administrator account in the superadmin group.

	All steps are idempotent: existing data is never overwritten. Only the
	config.conf file is regenerated on every start so that the environment
	variables stay the single source of truth.
*/

if (PHP_SAPI !== 'cli') {
	http_response_code(403);
	exit;
}

/**
 * Read an environment variable, falling back to a default for empty values.
 */
function env_value(string $name, string $default = ''): string {
	$value = getenv($name);
	if ($value === false || trim($value) === '') {
		return $default;
	}
	return $value;
}

/**
 * Print an error and stop with a non zero exit code.
 */
function fatal(string $message): void {
	fwrite(STDERR, "ERROR: " . $message . "\n");
	exit(1);
}

/**
 * Prepare a value for the ini style config file.
 *
 * The file is read twice: by the PHP config class and by the Lua scripts of
 * FreeSWITCH (resources/functions/config.lua splits a line at "=" and keeps the
 * remainder verbatim, quotes included). The values are therefore written
 * without quotes and must not contain a line break, a "=" or surrounding white
 * space.
 */
function config_value(string $value): string {
	if (preg_match('/[\r\n]/', $value)) {
		fatal('configuration values must not contain line breaks');
	}
	if (strpos($value, '=') !== false) {
		fatal('configuration values must not contain an equals sign');
	}
	if ($value !== trim($value)) {
		fatal('configuration values must not start or end with white space');
	}
	return $value;
}

/**
 * Run a FusionPBX CLI upgrade script and stop on failure.
 *
 * The output is only printed when the script fails, otherwise the container
 * log would be flooded with the CREATE TABLE statements of the first run.
 */
function run_php(string $script): void {
	echo "==> " . $script . "\n";
	$output = array();
	$exit_code = 0;
	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1', $output, $exit_code);
	if ($exit_code !== 0) {
		echo implode("\n", $output) . "\n";
		fatal($script . ' failed with exit code ' . $exit_code);
	}
}

/**
 * Copy a directory tree into another directory (creates it when needed).
 */
function copy_tree(string $source, string $destination): void {
	if (!is_dir($destination) && !@mkdir($destination, 0755, true)) {
		fatal('unable to create ' . $destination);
	}
	$handle = @opendir($source);
	if ($handle === false) {
		fatal('unable to read ' . $source);
	}
	while (($entry = readdir($handle)) !== false) {
		if ($entry === '.' || $entry === '..') {
			continue;
		}
		$from = $source . '/' . $entry;
		$to = $destination . '/' . $entry;
		if (is_dir($from)) {
			copy_tree($from, $to);
		} elseif (!@copy($from, $to)) {
			fatal('unable to copy ' . $from . ' to ' . $to);
		}
	}
	closedir($handle);
}

/**
 * Write a file and stop when that is not possible.
 */
function write_file(string $path, string $contents): void {
	if (@file_put_contents($path, $contents, LOCK_EX) === false) {
		fatal('unable to write ' . $path);
	}
}

/**
 * Create or update one entry of the FusionPBX default settings.
 *
 * The settings class of FusionPBX does not fall back to /etc/fusionpbx/config.conf
 * for the switch paths, the values have to exist in v_default_settings.
 */
function set_default_setting(PDO $pdo, string $category, string $subcategory, string $name, string $value, string $enabled = 'true'): void {
	$statement = $pdo->prepare(
		"select default_setting_uuid from v_default_settings "
		. "where default_setting_category = :category and default_setting_subcategory = :subcategory"
	);
	$statement->execute(array('category' => $category, 'subcategory' => $subcategory));
	$setting_uuid = $statement->fetchColumn();
	$params = array('name' => $name, 'value' => $value, 'enabled' => $enabled);
	if ($setting_uuid === false) {
		$statement = $pdo->prepare(
			"insert into v_default_settings (default_setting_uuid, default_setting_category, "
			. "default_setting_subcategory, default_setting_name, default_setting_value, default_setting_enabled) "
			. "values (gen_random_uuid(), :category, :subcategory, :name, :value, :enabled)"
		);
		$params['category'] = $category;
		$params['subcategory'] = $subcategory;
	} else {
		$statement = $pdo->prepare(
			"update v_default_settings set default_setting_name = :name, default_setting_value = :value, "
			. "default_setting_enabled = :enabled where default_setting_uuid = :uuid"
		);
		$params['uuid'] = $setting_uuid;
	}
	$statement->execute($params);
}

/**
 * Check whether a table exists in the public schema.
 */
function table_exists(PDO $pdo, string $table_name): bool {
	$sql = "select 1 from information_schema.tables ";
	$sql .= "where table_schema = 'public' and table_name = :table_name";
	$statement = $pdo->prepare($sql);
	$statement->execute(array('table_name' => $table_name));
	return $statement->fetchColumn() !== false;
}

// ---------------------------------------------------------------------------
// configuration from the environment
// ---------------------------------------------------------------------------
$app_root    = env_value('FUSIONPBX_ROOT', '/var/www/fusionpbx');
$config_dir  = env_value('FUSIONPBX_CONFIG_DIR', '/etc/fusionpbx');
$config_file = $config_dir . '/config.conf';
$cache_dir   = env_value('FUSIONPBX_CACHE_DIR', '/var/cache/fusionpbx');

$db_host     = env_value('DB_HOST', 'db');
$db_port     = env_value('DB_PORT', '5432');
$db_name     = env_value('DB_NAME', 'fusionpbx');
$db_username = env_value('DB_USERNAME', 'fusionpbx');
$db_password = env_value('DB_PASSWORD', '');
$db_sslmode  = env_value('DB_SSLMODE', 'prefer');

$tenant_domain  = strtolower(env_value('FUSIONPBX_DOMAIN', 'localhost'));
$admin_username = env_value('ADMIN_USERNAME', 'admin');
$admin_password = env_value('ADMIN_PASSWORD', '');
$admin_email    = env_value('ADMIN_EMAIL', '');

//"false" disables the secure cookie flag so plain http works in local setups
$cookie_secure = strtolower(env_value('FUSIONPBX_COOKIE_SECURE', 'false')) === 'true' ? 'true' : 'false';
//"false" skips schema/app-default upgrades on start (not recommended)
$run_upgrade = strtolower(env_value('FUSIONPBX_RUN_UPGRADE', 'true')) !== 'false';

$db_retries  = max(1, (int) env_value('DB_WAIT_RETRIES', '60'));
$db_interval = max(1, (int) env_value('DB_WAIT_INTERVAL', '2'));

//FreeSWITCH integration: the ESL port of the switch and the paths it shares
//with this container
$freeswitch_conf_dir = env_value('FREESWITCH_CONF_DIR', '/etc/freeswitch');
$esl_host            = env_value('ESL_HOST', 'freeswitch');
$esl_port            = env_value('ESL_PORT', '8021');
$esl_password        = env_value('ESL_PASSWORD', 'ClueCon');
$rtp_start_port      = env_value('FREESWITCH_RTP_START_PORT', '16384');
$rtp_end_port        = env_value('FREESWITCH_RTP_END_PORT', '16484');
$cdr_url             = env_value('FREESWITCH_CDR_URL', 'http://app/app/xml_cdr/xml_cdr_import.php');
//optional public address that the SIP profiles advertise to the phones
$external_ip         = env_value('FREESWITCH_EXTERNAL_IP', '');

// ---------------------------------------------------------------------------
// validate the values that end up in the config file or in SQL
// ---------------------------------------------------------------------------
if (!preg_match('/^[0-9]+$/', $db_port)) {
	fatal('DB_PORT must be a number');
}
foreach (array('DB_HOST' => $db_host, 'DB_NAME' => $db_name, 'DB_USERNAME' => $db_username) as $name => $value) {
	//the host, database and user are used unquoted in the connection string
	if (!preg_match('/^[A-Za-z0-9._-]+$/', $value)) {
		fatal($name . ' may only contain letters, digits, dot, dash and underscore');
	}
}
if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $tenant_domain)) {
	fatal('FUSIONPBX_DOMAIN must be a host name such as localhost or pbx.example.com');
}
if (!preg_match('/^[A-Za-z0-9._@-]+$/', $admin_username)) {
	fatal('ADMIN_USERNAME may only contain letters, digits, dot, dash, underscore and @');
}
foreach (array('ESL_PORT' => $esl_port, 'FREESWITCH_RTP_START_PORT' => $rtp_start_port, 'FREESWITCH_RTP_END_PORT' => $rtp_end_port) as $name => $value) {
	if (!preg_match('/^[0-9]{1,5}$/', $value) || (int) $value < 1 || (int) $value > 65535) {
		fatal($name . ' must be a port number between 1 and 65535');
	}
}
if ((int) $rtp_start_port > (int) $rtp_end_port) {
	fatal('FREESWITCH_RTP_START_PORT must be lower than FREESWITCH_RTP_END_PORT');
}
if (!preg_match('/^[A-Za-z0-9._-]{1,60}$/', $esl_password)) {
	//the password ends up in an ini file and in an xml attribute
	fatal('ESL_PASSWORD may only contain letters, digits, dot, dash and underscore');
}
if ($external_ip !== '' && !preg_match('/^[A-Za-z0-9.:_-]+$/', $external_ip)) {
	fatal('FREESWITCH_EXTERNAL_IP must be an ip address or a host name');
}
if (!preg_match('#^https?://[A-Za-z0-9._:/-]+$#', $cdr_url)) {
	fatal('FREESWITCH_CDR_URL must be an http or https url');
}

//generate an administrator password when none was provided
$generated_password = false;
if ($admin_password === '') {
	$admin_password = bin2hex(random_bytes(8));
	$generated_password = true;
}

// ---------------------------------------------------------------------------
// write /etc/fusionpbx/config.conf
// ---------------------------------------------------------------------------
if (!is_dir($config_dir) && !@mkdir($config_dir, 0755, true)) {
	fatal('unable to create ' . $config_dir);
}

$config_text  = "# FusionPBX configuration - generated by docker/fusionpbx-init.php\n";
$config_text .= "# The container environment is the source of truth, local edits are lost.\n";
$config_text .= "\n";
$config_text .= "#database system settings\n";
$config_text .= "database.0.type = " . config_value('pgsql') . "\n";
$config_text .= "database.0.host = " . config_value($db_host) . "\n";
$config_text .= "database.0.port = " . config_value($db_port) . "\n";
$config_text .= "database.0.sslmode = " . config_value($db_sslmode) . "\n";
$config_text .= "database.0.name = " . config_value($db_name) . "\n";
$config_text .= "database.0.username = " . config_value($db_username) . "\n";
$config_text .= "database.0.password = " . config_value($db_password) . "\n";
$config_text .= "\n";
$config_text .= "#database switch settings - FreeSWITCH is not part of this image\n";
$config_text .= "database.1.type = " . config_value('sqlite') . "\n";
$config_text .= "database.1.path = " . config_value('/var/lib/freeswitch/db') . "\n";
$config_text .= "database.1.name = " . config_value('core.db') . "\n";
$config_text .= "\n";
$config_text .= "#general settings\n";
$config_text .= "document.root = " . config_value($app_root) . "\n";
$config_text .= "project.path = " . config_value('') . "\n";
$config_text .= "temp.dir = " . config_value('/tmp') . "\n";
$config_text .= "php.dir = " . config_value(PHP_BINDIR) . "\n";
$config_text .= "php.bin = " . config_value('php') . "\n";
$config_text .= "\n";
$config_text .= "#security settings\n";
$config_text .= "security.header.content_security_policy.frame_ancestors = " . config_value('') . "\n";
$config_text .= "\n";
$config_text .= "#session settings\n";
$config_text .= "session.cookie_httponly = " . config_value('true') . "\n";
$config_text .= "session.cookie_secure = " . config_value($cookie_secure === 'true' ? 'true' : '') . "\n";
$config_text .= "session.cookie_samesite = " . config_value('Lax') . "\n";
$config_text .= "\n";
$config_text .= "#cache settings\n";
$config_text .= "cache.method = " . config_value('file') . "\n";
$config_text .= "cache.location = " . config_value($cache_dir) . "\n";
$config_text .= "cache.settings = " . config_value('true') . "\n";
$config_text .= "\n";
$config_text .= "#switch settings - paths are only used by optional FreeSWITCH features\n";
$config_text .= "switch.conf.dir = " . config_value('/etc/freeswitch') . "\n";
$config_text .= "switch.sounds.dir = " . config_value('/usr/share/freeswitch/sounds') . "\n";
$config_text .= "switch.database.dir = " . config_value('/var/lib/freeswitch/db') . "\n";
$config_text .= "switch.recordings.dir = " . config_value('/var/lib/freeswitch/recordings') . "\n";
$config_text .= "switch.storage.dir = " . config_value('/var/lib/freeswitch/storage') . "\n";
$config_text .= "switch.voicemail.dir = " . config_value('/var/lib/freeswitch/storage/voicemail') . "\n";
$config_text .= "switch.scripts.dir = " . config_value('/usr/share/freeswitch/scripts') . "\n";
$config_text .= "\n";
$config_text .= "#switch xml handler\n";
$config_text .= "xml_handler.fs_path = " . config_value('false') . "\n";
$config_text .= "xml_handler.reg_as_number_alias = " . config_value('false') . "\n";
$config_text .= "xml_handler.number_as_presence_id = " . config_value('true') . "\n";
$config_text .= "\n";
$config_text .= "#switch event socket - the web interface controls FreeSWITCH here\n";
$config_text .= "switch.event_socket.host = " . config_value($esl_host) . "\n";
$config_text .= "switch.event_socket.port = " . config_value($esl_port) . "\n";
$config_text .= "switch.event_socket.password = " . config_value($esl_password) . "\n";
$config_text .= "\n";
$config_text .= "#error reporting options: user,dev,all\n";
$config_text .= "error.reporting = " . config_value('user') . "\n";

if (@file_put_contents($config_file, $config_text, LOCK_EX) === false) {
	fatal('unable to write ' . $config_file);
}
@chmod($config_file, 0640);
echo "==> wrote " . $config_file . "\n";

// ---------------------------------------------------------------------------
// FreeSWITCH configuration
//
// The web container and the FreeSWITCH container share /etc/freeswitch: on the
// first start the configuration templates of the repository are copied there,
// afterwards the following files are managed by this script so that the
// compose environment stays the single source of truth:
//
//   autoload_configs/modules.conf.xml       modules compiled into the image
//   autoload_configs/event_socket.conf.xml  ESL listener used by the web ui
//   autoload_configs/xml_cdr.conf.xml       call detail records posted to us
//   autoload_configs/switch.conf.xml        RTP port range (published by docker)
//   vars.xml                                optional external ip for the SDP
// ---------------------------------------------------------------------------
if (!is_dir($freeswitch_conf_dir) && !@mkdir($freeswitch_conf_dir, 0755, true)) {
	fatal('unable to create ' . $freeswitch_conf_dir);
}

$template_dir = $app_root . '/app/switch/resources/conf';
if (!file_exists($freeswitch_conf_dir . '/freeswitch.xml')) {
	if (!is_dir($template_dir)) {
		fatal('the FreeSWITCH configuration templates are missing in ' . $template_dir);
	}
	copy_tree($template_dir, $freeswitch_conf_dir);
	echo "==> seeded the FreeSWITCH configuration in " . $freeswitch_conf_dir . "\n";
}

$autoload_dir = $freeswitch_conf_dir . '/autoload_configs';
if (!is_dir($autoload_dir) && !@mkdir($autoload_dir, 0755, true)) {
	fatal('unable to create ' . $autoload_dir);
}

//modules - keep in sync with docker/freeswitch-modules.conf
//mod_lua has to be loaded before mod_sofia, mod_dialplan_xml and
//mod_event_socket: those read their configuration through the FusionPBX lua
//xml handler, which only works once mod_lua is up (otherwise FreeSWITCH starts
//without sip profiles and the event socket falls back to the loopback acl).
$modules = array(
	'mod_console',
	'mod_logfile',
	'mod_pgsql',
	'mod_lua',
	'mod_event_socket',
	'mod_commands',
	'mod_dptools',
	'mod_sofia',
	'mod_loopback',
	'mod_dialplan_xml',
	'mod_xml_cdr',
	'mod_hash',
	'mod_db',
	'mod_expr',
	'mod_esf',
	'mod_fifo',
	'mod_callcenter',
	'mod_conference',
	'mod_voicemail',
	'mod_valet_parking',
	'mod_httapi',
	'mod_sms',
	'mod_curl',
	'mod_sndfile',
	'mod_native_file',
	'mod_local_stream',
	'mod_tone_stream',
	'mod_g723_1',
	'mod_g729',
	'mod_opus',
	'mod_say_en',
	'mod_say_zh'
);
$xml  = "<configuration name=\"modules.conf\" description=\"Modules\">\n";
$xml .= "\t<!-- generated by docker/fusionpbx-init.php, matches docker/freeswitch-modules.conf -->\n";
$xml .= "\t<modules>\n";
foreach ($modules as $module) {
	$xml .= "\t\t<load module=\"" . $module . "\"/>\n";
}
$xml .= "\t</modules>\n";
$xml .= "</configuration>\n";
write_file($autoload_dir . '/modules.conf.xml', $xml);

//the FusionPBX templates load the video module mod_av after the other modules,
//it is not part of this image, so the file is written empty
$xml  = "<configuration name=\"post_load_modules.conf\" description=\"Modules\">\n";
$xml .= "\t<!-- generated by docker/fusionpbx-init.php: mod_av is not built -->\n";
$xml .= "\t<modules>\n";
$xml .= "\t</modules>\n";
$xml .= "</configuration>\n";
write_file($autoload_dir . '/post_load_modules.conf.xml', $xml);

//event socket - the web interface connects to this listener
$xml  = "<configuration name=\"event_socket.conf\" description=\"Socket Client\">\n";
$xml .= "\t<settings>\n";
$xml .= "\t\t<param name=\"nat-map\" value=\"false\"/>\n";
$xml .= "\t\t<param name=\"listen-ip\" value=\"0.0.0.0\"/>\n";
$xml .= "\t\t<param name=\"listen-port\" value=\"" . $esl_port . "\"/>\n";
$xml .= "\t\t<param name=\"password\" value=\"" . $esl_password . "\"/>\n";
$xml .= "\t\t<!-- the docker access control is created below and allows the loopback\n";
$xml .= "\t\t     address and the private docker networks -->\n";
$xml .= "\t\t<param name=\"apply-inbound-acl\" value=\"docker\"/>\n";
$xml .= "\t</settings>\n";
$xml .= "</configuration>\n";
write_file($autoload_dir . '/event_socket.conf.xml', $xml);

//xml cdr - every call is posted to the web interface and stored in v_xml_cdr
$xml  = "<configuration name=\"xml_cdr.conf\" description=\"XML CDR CURL logger\">\n";
$xml .= "\t<settings>\n";
$xml .= "\t\t<!-- generated by docker/fusionpbx-init.php -->\n";
$xml .= "\t\t<param name=\"url\" value=\"" . $cdr_url . "\"/>\n";
$xml .= "\t\t<!-- basic auth, xml_cdr_import.php compares it with the cred param -->\n";
$xml .= "\t\t<param name=\"cred\" value=\"freeswitch:" . $esl_password . "\"/>\n";
$xml .= "\t\t<param name=\"retries\" value=\"2\"/>\n";
$xml .= "\t\t<param name=\"delay\" value=\"1\"/>\n";
$xml .= "\t\t<param name=\"log-dir\" value=\"\"/>\n";
$xml .= "\t\t<param name=\"log-b-leg\" value=\"false\"/>\n";
$xml .= "\t\t<param name=\"prefix-a-leg\" value=\"true\"/>\n";
$xml .= "\t\t<param name=\"encode\" value=\"true\"/>\n";
$xml .= "\t\t<param name=\"disable-100-continue\" value=\"true\"/>\n";
$xml .= "\t</settings>\n";
$xml .= "</configuration>\n";
write_file($autoload_dir . '/xml_cdr.conf.xml', $xml);

//rtp port range - only the published range can be used by docker
$switch_conf = $autoload_dir . '/switch.conf.xml';
if (file_exists($switch_conf)) {
	$contents = file_get_contents($switch_conf);
	$contents = preg_replace(
		'#<!--\s*<param name="rtp-start-port" value="[0-9]+"/>\s*-->#',
		'<param name="rtp-start-port" value="' . $rtp_start_port . '"/>',
		$contents
	);
	$contents = preg_replace(
		'#<!--\s*<param name="rtp-end-port" value="[0-9]+"/>\s*-->#',
		'<param name="rtp-end-port" value="' . $rtp_end_port . '"/>',
		$contents
	);
	write_file($switch_conf, $contents);
}

//external address advertised in the session description (nat / port mapping)
if ($external_ip !== '') {
	$vars_conf = $freeswitch_conf_dir . '/vars.xml';
	if (file_exists($vars_conf)) {
		$contents = file_get_contents($vars_conf);
		$contents = preg_replace('#data="external_rtp_ip=[^"]*"#', 'data="external_rtp_ip=' . $external_ip . '"', $contents);
		$contents = preg_replace('#data="external_sip_ip=[^"]*"#', 'data="external_sip_ip=' . $external_ip . '"', $contents);
		write_file($vars_conf, $contents);
	}
}

//lua scripts - normally copied by the switch_files class while the application
//defaults are applied, done here as well so that FreeSWITCH also works when the
//upgrades are disabled
$scripts_dir = '/usr/share/freeswitch/scripts';
if (!file_exists($scripts_dir . '/app/xml_handler/index.lua')) {
	$scripts_source = $app_root . '/app/switch/resources/scripts';
	if (is_dir($scripts_source)) {
		copy_tree($scripts_source, $scripts_dir);
		echo "==> copied the FreeSWITCH lua scripts to " . $scripts_dir . "\n";
	}
}
echo "==> wrote the FreeSWITCH configuration files in " . $autoload_dir . "\n";

// ---------------------------------------------------------------------------
// wait for PostgreSQL
// ---------------------------------------------------------------------------
$dsn = 'pgsql:host=' . $db_host . ';port=' . $db_port . ';dbname=' . $db_name;
$pdo = null;
for ($attempt = 1; $attempt <= $db_retries; $attempt++) {
	try {
		$pdo = new PDO($dsn, $db_username, $db_password, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
		$pdo->query('select 1');
		break;
	} catch (PDOException $error) {
		$pdo = null;
		echo "==> waiting for database " . $db_host . ":" . $db_port . " (" . $attempt . "/" . $db_retries . "): " . $error->getMessage() . "\n";
		sleep($db_interval);
	}
}
if ($pdo === null) {
	fatal('database ' . $db_host . ':' . $db_port . ' is not reachable');
}
echo "==> database is reachable\n";

// ---------------------------------------------------------------------------
// database schema
// ---------------------------------------------------------------------------
$schema_ready = table_exists($pdo, 'v_users');
if (!$schema_ready || $run_upgrade) {
	run_php($app_root . '/core/upgrade/upgrade_schema.php');
	$schema_ready = table_exists($pdo, 'v_users');
}
if (!$schema_ready) {
	fatal('the FusionPBX database schema could not be created');
}

// ---------------------------------------------------------------------------
// switch paths
//
// The FusionPBX settings class returns an empty string for these keys when the
// rows are empty - it does not fall back to config.conf. The web interface uses
// them to write and read the FreeSWITCH configuration.
// ---------------------------------------------------------------------------
foreach (array(
	'conf' => $freeswitch_conf_dir,
	'dialplan' => $freeswitch_conf_dir . '/dialplan',
	'extensions' => $freeswitch_conf_dir . '/directory',
	'sip_profiles' => $freeswitch_conf_dir . '/sip_profiles',
	'languages' => $freeswitch_conf_dir . '/languages',
	'scripts' => '/usr/share/freeswitch/scripts',
	'sounds' => '/usr/share/freeswitch/sounds',
	'database' => '/var/lib/freeswitch/db',
	'recordings' => '/var/lib/freeswitch/recordings',
	'storage' => '/var/lib/freeswitch/storage',
	'voicemail' => '/var/lib/freeswitch/storage/voicemail'
) as $subcategory => $path) {
	set_default_setting($pdo, 'switch', $subcategory, 'text', $path);
}
unset($subcategory, $path);

// ---------------------------------------------------------------------------
// call detail record import
//
// FreeSWITCH posts every call to app/xml_cdr/xml_cdr_import.php. The endpoint
// only accepts the request when the "cdr http_enabled" setting is enabled, and
// the default "cdr cidr" filter (127.0.0.1/32) would reject the freeswitch
// container - the request is authenticated with the cred parameter of
// xml_cdr.conf.xml instead. Both settings are managed here.
// ---------------------------------------------------------------------------
set_default_setting($pdo, 'cdr', 'http_enabled', 'boolean', 'true');
set_default_setting($pdo, 'cdr', 'cidr', 'text', '', 'false');
echo "==> configured the switch paths and the call detail record import\n";

// ---------------------------------------------------------------------------
// bootstrap the application (database connection, settings, helpers)
// ---------------------------------------------------------------------------
chdir($app_root);
require_once $app_root . '/resources/require.php';

// ---------------------------------------------------------------------------
// initial domain - the domain name must match the host used in the browser
// ---------------------------------------------------------------------------
$sql = "select domain_uuid from v_domains ";
$sql .= "where lower(domain_name) = lower(:domain_name)";
$tenant_domain_uuid = $database->select($sql, array('domain_name' => $tenant_domain), 'column');
if (empty($tenant_domain_uuid)) {
	$tenant_domain_uuid = uuid();
	$sql = "insert into v_domains (domain_uuid, domain_name, domain_enabled) ";
	$sql .= "values (:domain_uuid, :domain_name, 'true')";
	$result = $database->execute($sql, array('domain_uuid' => $tenant_domain_uuid, 'domain_name' => $tenant_domain));
	if ($result === false) {
		fatal('unable to create the domain ' . $tenant_domain . ': ' . ($database->message['message'] ?? 'unknown error'));
	}
	echo "==> created domain " . $tenant_domain . "\n";
}
else {
	echo "==> domain " . $tenant_domain . " already exists\n";
}
unset($sql, $result);

// ---------------------------------------------------------------------------
// application defaults (menus, groups, permissions, default settings)
// ---------------------------------------------------------------------------
$sql = "select group_uuid from v_groups ";
$sql .= "where domain_uuid is null and group_name = 'superadmin'";
$superadmin_group_uuid = $database->select($sql, null, 'column');
unset($sql);
if (empty($superadmin_group_uuid) || $run_upgrade) {
	run_php($app_root . '/core/upgrade/upgrade_domains.php');
	$sql = "select group_uuid from v_groups ";
	$sql .= "where domain_uuid is null and group_name = 'superadmin'";
	$superadmin_group_uuid = $database->select($sql, null, 'column');
	unset($sql);
}
if (empty($superadmin_group_uuid)) {
	fatal('the superadmin group is missing, application defaults were not applied');
}

// ---------------------------------------------------------------------------
// FreeSWITCH event socket access control
//
// The web interface connects to the event socket from another container while
// FreeSWITCH only allows the loopback address by default. A "docker" access
// control with the loopback and the private networks is stored here, the lua
// xml handler turns it into acl.conf and event_socket.conf.xml uses it
// (apply-inbound-acl).
// ---------------------------------------------------------------------------
$sql = "select access_control_uuid from v_access_controls ";
$sql .= "where lower(access_control_name) = 'docker'";
$access_control_uuid = $database->select($sql, null, 'column');
unset($sql);
if (empty($access_control_uuid)) {
	$access_control_uuid = uuid();
	$sql = "insert into v_access_controls ";
	$sql .= "(access_control_uuid, access_control_name, access_control_default, access_control_description, insert_date) ";
	$sql .= "values (:access_control_uuid, 'docker', 'deny', :description, now())";
	$result = $database->execute($sql, array(
		'access_control_uuid' => $access_control_uuid,
		'description' => 'loopback and private networks, used by the FreeSWITCH event socket'
	));
	if ($result === false) {
		fatal('unable to create the docker access control: ' . ($database->message['message'] ?? 'unknown error'));
	}
	foreach (array('127.0.0.1/32', '::1/128', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16') as $cidr) {
		$sql = "insert into v_access_control_nodes ";
		$sql .= "(access_control_node_uuid, access_control_uuid, node_type, node_cidr) ";
		$sql .= "values (:node_uuid, :access_control_uuid, 'allow', :cidr)";
		$result = $database->execute($sql, array(
			'node_uuid' => uuid(),
			'access_control_uuid' => $access_control_uuid,
			'cidr' => $cidr
		));
		if ($result === false) {
			fatal('unable to create the docker access control node ' . $cidr . ': ' . ($database->message['message'] ?? 'unknown error'));
		}
	}
	echo "==> created the docker access control for the event socket\n";
}
unset($sql, $result, $cidr);

// ---------------------------------------------------------------------------
// administrator account
// ---------------------------------------------------------------------------
$sql = "select user_uuid from v_users ";
$sql .= "where domain_uuid = :domain_uuid and lower(username) = lower(:username)";
$admin_user_uuid = $database->select($sql, array('domain_uuid' => $tenant_domain_uuid, 'username' => $admin_username), 'column');
unset($sql);
if (empty($admin_user_uuid)) {
	$admin_user_uuid = uuid();
	$password_hash = password_hash($admin_password, PASSWORD_DEFAULT);

	$sql = "insert into v_users ";
	$sql .= "(user_uuid, domain_uuid, username, password, user_email, user_enabled) ";
	$sql .= "values (:user_uuid, :domain_uuid, :username, :password, :user_email, 'true')";
	$result = $database->execute($sql, array(
		'user_uuid' => $admin_user_uuid,
		'domain_uuid' => $tenant_domain_uuid,
		'username' => $admin_username,
		'password' => $password_hash,
		'user_email' => ($admin_email !== '' ? $admin_email : null)
	));
	if ($result === false) {
		fatal('unable to create the administrator account: ' . ($database->message['message'] ?? 'unknown error'));
	}

	$sql = "insert into v_user_groups ";
	$sql .= "(user_group_uuid, domain_uuid, group_name, group_uuid, user_uuid) ";
	$sql .= "values (:user_group_uuid, :domain_uuid, 'superadmin', :group_uuid, :user_uuid)";
	$result = $database->execute($sql, array(
		'user_group_uuid' => uuid(),
		'domain_uuid' => $tenant_domain_uuid,
		'group_uuid' => $superadmin_group_uuid,
		'user_uuid' => $admin_user_uuid
	));
	if ($result === false) {
		fatal('unable to add the administrator to the superadmin group: ' . ($database->message['message'] ?? 'unknown error'));
	}
	unset($sql, $result);

	echo "\n";
	echo "==============================================================\n";
	echo " FusionPBX initialisation finished\n";
	echo "   URL:      http://" . $tenant_domain . "/\n";
	echo "   Domain:   " . $tenant_domain . "\n";
	echo "   Username: " . $admin_username . "\n";
	if ($generated_password) {
		echo "   Password: " . $admin_password . " (generated, change it after login)\n";
	}
	else {
		echo "   Password: (value of ADMIN_PASSWORD)\n";
	}
	echo "==============================================================\n";
	echo "\n";
}
else {
	echo "==> administrator account " . $admin_username . " already exists\n";
}

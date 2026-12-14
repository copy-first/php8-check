<?php
declare(strict_types=1);

namespace CopyFirst\Php8Check;

/**
 * Names that PHP removed or deprecated. Source: the UPGRADING files of php-src, 7.0 to 8.6.
 * Format of a function entry: [deprecated in, removed in, what to use instead]; null = not (yet).
 * tests/run.php compares the tables with the functions of the PHP that runs the tests.
 */
final class Tables
{
    private const MYSQL = 'mysqli or PDO with prepared statements';
    private const PREG = 'preg_match() / preg_replace() with the u and i flags as needed';
    private const PECL = ' (moved out of PHP; works only if the PECL extension is installed)';

    /** @return array<string, array{?string, ?string, string}> */
    public static function functions(): array
    {
        static $t = null;
        if ($t !== null) {
            return $t;
        }
        $t = [];
        $add = static function (?string $dep, ?string $rem, string $fix, string $names) use (&$t): void {
            foreach (preg_split('/\s+/', trim($names)) as $n) {
                $t[$n] = [$dep, $rem, $fix];
            }
        };
        // removed before PHP 7
        $add('5.3', '5.4', '$_SESSION', 'session_register session_unregister session_is_registered');
        $add('5.3', '5.4', '~Read $_GET / $_POST directly', 'import_request_variables');
        $add('5.3', '5.4', '~LOG_* constants are always defined, delete the call', 'define_syslog_variables');
        $add(null, '5.5', '~Delete the call', 'php_logo_guid zend_logo_guid php_real_logo_guid php_egg_logo_guid');
        $add('5.3', '5.4', 'the mysqli_stmt_* function of the same name', 'mysqli_bind_param mysqli_bind_result mysqli_fetch mysqli_param_count mysqli_get_metadata mysqli_send_long_data');
        $add('5.3', '5.4', 'mysqli_character_set_name()', 'mysqli_client_encoding');
        // 7.0
        $add('5.3', '7.0', self::PREG, 'ereg eregi ereg_replace eregi_replace sql_regcase');
        $add('5.3', '7.0', 'explode() for a plain separator, preg_split() for a pattern', 'split spliti');
        $add('5.3', '7.0', 'call_user_func([$object, $method], ...)', 'call_user_method call_user_method_array');
        $add('5.3', '7.0', '~Magic quotes no longer exist, delete the call', 'set_magic_quotes_runtime magic_quotes_runtime');
        $add('5.3', '7.0', 'stream_set_blocking()', 'set_socket_blocking');
        $add('5.5', '7.0', self::MYSQL, 'mysql_affected_rows mysql_client_encoding mysql_close mysql_connect mysql_create_db mysql_data_seek mysql_db_name mysql_db_query mysql_dbname mysql_drop_db mysql_errno mysql_error mysql_escape_string mysql_fetch_array mysql_fetch_assoc mysql_fetch_field mysql_fetch_lengths mysql_fetch_object mysql_fetch_row mysql_field_flags mysql_field_len mysql_field_name mysql_field_seek mysql_field_table mysql_field_type mysql_fieldflags mysql_fieldlen mysql_fieldname mysql_fieldtable mysql_fieldtype mysql_free_result mysql_freeresult mysql_get_client_info mysql_get_host_info mysql_get_proto_info mysql_get_server_info mysql_info mysql_insert_id mysql_list_dbs mysql_list_fields mysql_list_processes mysql_list_tables mysql_listdbs mysql_listfields mysql_listtables mysql_num_fields mysql_num_rows mysql_numfields mysql_numrows mysql_pconnect mysql_ping mysql_query mysql_real_escape_string mysql_result mysql_select_db mysql_selectdb mysql_set_charset mysql_stat mysql_table_name mysql_tablename mysql_thread_id mysql_unbuffered_query');
        $add(null, '7.0', 'the sqlsrv extension or PDO', 'mssql_bind mssql_close mssql_connect mssql_data_seek mssql_execute mssql_fetch_array mssql_fetch_assoc mssql_fetch_batch mssql_fetch_field mssql_fetch_object mssql_fetch_row mssql_field_length mssql_field_name mssql_field_seek mssql_field_type mssql_free_result mssql_free_statement mssql_get_last_message mssql_guid_string mssql_init mssql_min_error_severity mssql_min_message_severity mssql_next_result mssql_num_fields mssql_num_rows mssql_pconnect mssql_query mssql_result mssql_rows_affected mssql_select_db');
        $add(null, '7.0', 'PDO with the dblib driver', 'sybase_affected_rows sybase_close sybase_connect sybase_data_seek sybase_fetch_array sybase_fetch_assoc sybase_fetch_field sybase_fetch_object sybase_fetch_row sybase_field_seek sybase_free_result sybase_get_last_message sybase_num_fields sybase_num_rows sybase_pconnect sybase_query sybase_result sybase_select_db sybase_unbuffered_query');
        $add(null, '7.0', 'imagettftext() with a TrueType font', 'imagepsbbox imagepsencodefont imagepsextendfont imagepsfreefont imagepsloadfont imagepsslantfont imagepstext');
        $add('5.5', '7.0', 'datefmt_set_timezone()', 'datefmt_set_timezone_id');
        $add('5.5', '7.0', 'openssl_encrypt() / openssl_decrypt()', 'mcrypt_generic_end mcrypt_ecb mcrypt_cbc mcrypt_cfb mcrypt_ofb');
        // 7.1 to 7.4
        $add('7.1', '7.2', 'openssl_encrypt() / openssl_decrypt(), random_bytes()' . self::PECL, 'mcrypt_create_iv mcrypt_decrypt mcrypt_encrypt mcrypt_enc_get_algorithms_name mcrypt_enc_get_block_size mcrypt_enc_get_iv_size mcrypt_enc_get_key_size mcrypt_enc_get_modes_name mcrypt_enc_get_supported_key_sizes mcrypt_enc_is_block_algorithm mcrypt_enc_is_block_algorithm_mode mcrypt_enc_is_block_mode mcrypt_enc_self_test mcrypt_generic mcrypt_generic_deinit mcrypt_generic_init mcrypt_get_block_size mcrypt_get_cipher_name mcrypt_get_iv_size mcrypt_get_key_size mcrypt_list_algorithms mcrypt_list_modes mcrypt_module_close mcrypt_module_get_algo_block_size mcrypt_module_get_algo_key_size mcrypt_module_get_supported_key_sizes mcrypt_module_is_block_algorithm mcrypt_module_is_block_algorithm_mode mcrypt_module_is_block_mode mcrypt_module_open mcrypt_module_self_test mdecrypt_generic');
        $add(null, '7.4', 'PDO with the firebird driver' . self::PECL, 'ibase_affected_rows ibase_blob_add ibase_blob_cancel ibase_blob_close ibase_blob_create ibase_blob_echo ibase_blob_get ibase_blob_import ibase_blob_info ibase_blob_open ibase_close ibase_commit ibase_commit_ret ibase_connect ibase_drop_db ibase_errcode ibase_errmsg ibase_execute ibase_fetch_assoc ibase_fetch_object ibase_fetch_row ibase_field_info ibase_free_query ibase_free_result ibase_gen_id ibase_num_fields ibase_num_params ibase_param_info ibase_pconnect ibase_prepare ibase_query ibase_rollback ibase_rollback_ret ibase_service_attach ibase_trans');
        $add(null, '7.4', 'json_encode() / json_decode()' . self::PECL, 'wddx_add_vars wddx_deserialize wddx_packet_end wddx_packet_start wddx_serialize_value wddx_serialize_vars');
        $add(null, '7.4', 'iconv() or mb_convert_encoding()' . self::PECL, 'recode recode_string recode_file');
        // 8.0
        $add('7.2', '8.0', 'foreach', 'each');
        $add('7.2', '8.0', 'an anonymous function', 'create_function');
        $add('7.4', '8.0', '~Magic quotes no longer exist, delete the call', 'get_magic_quotes_gpc get_magic_quotes_runtime');
        $add('7.4', '8.0', 'is_float()', 'is_real');
        $add('7.4', '8.0', 'NumberFormatter or number_format()', 'money_format');
        $add('7.4', '8.0', 'strip_tags(fgets($handle))', 'fgetss gzgetss');
        $add('7.4', '8.0', 'iconv() or mb_convert_encoding()', 'convert_cyr_string');
        $add('7.4', '8.0', 'nl2br(hebrev($text))', 'hebrevc');
        $add('7.4', '8.0', "ini_restore('include_path')", 'restore_include_path');
        $add('7.4', '8.0', '~Your own code, there is no direct replacement', 'ezmlm_hash oci_internal_debug ociinternaldebug');
        $add('7.2', '8.0', 'exif_read_data()', 'read_exif_data');
        $add('7.2', '8.0', 'imagewbmp()', 'png2wbmp jpeg2wbmp image2wbmp');
        $add('7.2', '8.0', 'gmp_random_bits() or gmp_random_range()', 'gmp_random');
        $add(null, '8.0', 'imap_headerinfo()', 'imap_header');
        $add('7.0', '8.0', '~Sort the entries in PHP', 'ldap_sort');
        $add('7.4', '8.0', 'ldap_search() with the $controls argument', 'ldap_control_paged_result ldap_control_paged_result_response');
        $add('7.3', '8.0', 'the mb_ereg_* function of the same name', 'mbregex_encoding mbereg mberegi mbereg_replace mberegi_replace mbsplit mbereg_match mbereg_search mbereg_search_pos mbereg_search_regs mbereg_search_init mbereg_search_getregs mbereg_search_getpos mbereg_search_setpos');
        $add(null, '8.0', 'a Composer package for XML-RPC' . self::PECL, 'xmlrpc_decode xmlrpc_decode_request xmlrpc_encode xmlrpc_encode_request xmlrpc_get_type xmlrpc_is_fault xmlrpc_parse_method_descriptions xmlrpc_server_add_introspection_data xmlrpc_server_call_method xmlrpc_server_create xmlrpc_server_destroy xmlrpc_server_register_introspection_callback xmlrpc_server_register_method xmlrpc_set_type');
        $add('8.0', null, '~The object is freed automatically; delete the call', 'openssl_x509_free openssl_pkey_free openssl_free_key shmop_close');
        $add('8.0', null, 'the ZipArchive class', 'zip_open zip_close zip_read zip_entry_open zip_entry_close zip_entry_read zip_entry_name zip_entry_filesize zip_entry_compressedsize zip_entry_compressionmethod');
        $add('8.0', null, '~External entities are off by default; delete the call', 'libxml_disable_entity_loader');
        // 8.0, extensions pgsql and enchant
        foreach ([
            'pg_errormessage' => 'pg_last_error',
            'pg_numrows' => 'pg_num_rows',
            'pg_numfields' => 'pg_num_fields',
            'pg_cmdtuples' => 'pg_affected_rows',
            'pg_fieldname' => 'pg_field_name',
            'pg_fieldsize' => 'pg_field_size',
            'pg_fieldtype' => 'pg_field_type',
            'pg_fieldnum' => 'pg_field_num',
            'pg_result' => 'pg_fetch_result',
            'pg_fieldprtlen' => 'pg_field_prtlen',
            'pg_fieldisnull' => 'pg_field_is_null',
            'pg_freeresult' => 'pg_free_result',
            'pg_getlastoid' => 'pg_last_oid',
            'pg_locreate' => 'pg_lo_create',
            'pg_lounlink' => 'pg_lo_unlink',
            'pg_loopen' => 'pg_lo_open',
            'pg_loclose' => 'pg_lo_close',
            'pg_loread' => 'pg_lo_read',
            'pg_lowrite' => 'pg_lo_write',
            'pg_loreadall' => 'pg_lo_read_all',
            'pg_loimport' => 'pg_lo_import',
            'pg_loexport' => 'pg_lo_export',
            'pg_setclientencoding' => 'pg_set_client_encoding',
            'pg_clientencoding' => 'pg_client_encoding',
        ] as $old => $now) {
            $add('8.0', null, $now . '()', $old);
        }
        $add('8.0', null, 'enchant_dict_add()', 'enchant_dict_add_to_personal');
        $add('8.0', null, 'enchant_dict_is_added()', 'enchant_dict_is_in_session');
        $add('8.0', null, '~The object is freed automatically; delete the call', 'enchant_broker_free enchant_broker_free_dict');
        $add('8.0', null, '~There is no replacement; delete the call', 'enchant_broker_set_dict_path enchant_broker_get_dict_path');
        // 8.1 to 8.3
        $add('8.1', null, 'date() or IntlDateFormatter::format()', 'strftime gmstrftime');
        $add('8.1', null, 'date_parse_from_format()', 'strptime');
        $add('8.1', null, 'date_sun_info()', 'date_sunrise date_sunset');
        $add('8.1', null, 'the hash_*() functions', 'mhash mhash_keygen_s2k mhash_count mhash_get_block_size mhash_get_hash_name');
        $add('8.1', null, 'your own table output', 'odbc_result_all');
        $add('8.2', null, "mb_convert_encoding(\$text, 'UTF-8', 'ISO-8859-1') or the reverse", 'utf8_encode utf8_decode');
        $add('8.3', null, 'the zend.assertions and assert.exception settings', 'assert_options');
        // 8.4
        $add('8.4', null, '\Random\Randomizer::getFloat()', 'lcg_value');
        $add('8.4', null, 'callable arrays such as [$object, "method"] in the xml_set_*_handler() calls', 'xml_set_object');
        $add('8.4', null, '~Reconnect no longer exists; delete the call', 'mysqli_ping');
        $add('8.4', null, 'the SQL command KILL', 'mysqli_kill');
        $add('8.4', null, 'the SQL command FLUSH', 'mysqli_refresh');
        $add('8.4', null, 'IntlCalendar::setDate() or IntlCalendar::setDateTime()', 'intlcal_set');
        $add('8.4', null, 'IntlGregorianCalendar::createFromDate() or IntlGregorianCalendar::createFromDateTime()', 'intlgregcal_create_instance');
        // 8.5
        $add('8.5', null, '~The object is freed automatically; delete the call', 'curl_close curl_share_close finfo_close imagedestroy xml_parser_free');
        $add('8.5', null, 'mysqli_stmt_execute()', 'mysqli_execute');
        $add('8.5', null, 'stream_set_timeout()', 'socket_set_timeout');
        // 8.6
        $add('8.6', null, 'is_int()', 'is_integer is_long');
        $add('8.6', null, 'is_float()', 'is_double');
        $add('8.6', null, 'floatval()', 'doubleval');
        $add('8.6', null, 'spl_object_id()', 'spl_object_hash');
        $add('8.6', null, 'ReflectionExtension::getClassNames()', 'spl_classes');
        $add('8.6', null, 'Collator::compare()', 'strcoll');
        $add('8.6', null, 'mysqli_prepare()', 'mysqli_stmt_init');
        $add('8.6', null, 'mysqli_character_set_name()', 'mysqli_get_charset');
        $add('8.6', null, 'a library for phonetic matching', 'metaphone');
        $add('8.6', null, 'the preg_* functions with the u modifier', 'mb_ereg mb_eregi mb_ereg_replace mb_eregi_replace mb_ereg_replace_callback mb_split mb_ereg_match mb_ereg_search mb_ereg_search_pos mb_ereg_search_regs mb_ereg_search_init mb_ereg_search_getregs mb_ereg_search_getpos mb_ereg_search_setpos mb_regex_encoding mb_regex_set_options');
        return $t;
    }

    /** Extensions that left PHP itself: prefix => [removed in, extension, pattern of the function names]. */
    public const MOVED = [
        'imap_' => ['8.4', 'imap'],
        'oci_' => ['8.4', 'oci8'],
        'pspell_' => ['8.4', 'pspell'],
    ];

    /** Constants: [deprecated in, removed in, replacement]. */
    public const CONSTANTS = [
        'MYSQL_ASSOC' => ['5.5', '7.0', 'MYSQLI_ASSOC or PDO::FETCH_ASSOC'],
        'MYSQL_NUM' => ['5.5', '7.0', 'MYSQLI_NUM or PDO::FETCH_NUM'],
        'MYSQL_BOTH' => ['5.5', '7.0', 'MYSQLI_BOTH or PDO::FETCH_BOTH'],
        'FILTER_SANITIZE_MAGIC_QUOTES' => ['7.4', '8.0', 'FILTER_SANITIZE_ADD_SLASHES'],
        'FILTER_FLAG_SCHEME_REQUIRED' => ['7.3', '8.0', '~The scheme is always required'],
        'FILTER_FLAG_HOST_REQUIRED' => ['7.3', '8.0', '~The host is always required'],
        'INPUT_REQUEST' => [null, '8.0', '$_REQUEST with filter_var()'],
        'INPUT_SESSION' => [null, '8.0', '$_SESSION with filter_var()'],
        'INTL_IDNA_VARIANT_2003' => ['7.2', '8.0', 'INTL_IDNA_VARIANT_UTS46'],
        'ASSERT_QUIET_EVAL' => [null, '8.0', '~Delete it'],
        'MB_OVERLOAD_MAIL' => ['7.2', '8.0', 'the mb_* functions'],
        'MB_OVERLOAD_STRING' => ['7.2', '8.0', 'the mb_* functions'],
        'MB_OVERLOAD_REGEX' => ['7.2', '8.0', 'the mb_* functions'],
        'ENCHANT_MYSPELL' => ['8.0', null, '~Delete it'],
        'ENCHANT_ISPELL' => ['8.0', null, '~Delete it'],
        'FILTER_SANITIZE_STRING' => ['8.1', null, 'htmlspecialchars() on output, strip_tags() if tags must go'],
        'FILTER_SANITIZE_STRIPPED' => ['8.1', null, 'htmlspecialchars() on output, strip_tags() if tags must go'],
        'FILE_BINARY' => ['8.1', null, '~Delete it'],
        'FILE_TEXT' => ['8.1', null, '~Delete it'],
        'ASSERT_ACTIVE' => ['8.3', null, 'the zend.assertions setting'],
        'ASSERT_BAIL' => ['8.3', null, 'the zend.assertions setting'],
        'ASSERT_CALLBACK' => ['8.3', null, 'the zend.assertions setting'],
        'ASSERT_WARNING' => ['8.3', null, 'the zend.assertions setting'],
        'ASSERT_EXCEPTION' => ['8.3', null, 'the zend.assertions setting'],
        'E_STRICT' => ['8.4', null, '~This error level no longer exists'],
        'SUNFUNCS_RET_TIMESTAMP' => ['8.4', null, 'date_sun_info()'],
        'SUNFUNCS_RET_STRING' => ['8.4', null, 'date_sun_info()'],
        'SUNFUNCS_RET_DOUBLE' => ['8.4', null, 'date_sun_info()'],
        'CURLOPT_BINARYTRANSFER' => ['8.4', null, '~Delete it'],
        'DATE_RFC7231' => ['8.5', null, "the format 'D, d M Y H:i:s \\G\\M\\T' in UTC"],
    ];

    /** Predefined variables: name => [removed in, replacement]. */
    public const VARIABLES = [
        '$HTTP_GET_VARS' => ['5.4', '$_GET'],
        '$HTTP_POST_VARS' => ['5.4', '$_POST'],
        '$HTTP_COOKIE_VARS' => ['5.4', '$_COOKIE'],
        '$HTTP_SERVER_VARS' => ['5.4', '$_SERVER'],
        '$HTTP_ENV_VARS' => ['5.4', '$_ENV'],
        '$HTTP_SESSION_VARS' => ['5.4', '$_SESSION'],
        '$HTTP_POST_FILES' => ['5.4', '$_FILES'],
        '$HTTP_RAW_POST_DATA' => ['7.0', "file_get_contents('php://input')"],
        '$php_errormsg' => ['8.0', 'error_get_last()'],
    ];

    /** Names that a class, interface or trait may no longer have: name => since. */
    public const RESERVED_CLASS = [
        'string' => '7.0', 'int' => '7.0', 'float' => '7.0', 'bool' => '7.0', 'null' => '7.0', 'true' => '7.0', 'false' => '7.0',
        'void' => '7.1', 'iterable' => '7.1', 'object' => '7.2', 'fn' => '7.4', 'mixed' => '8.0', 'match' => '8.0',
        'never' => '8.1', 'readonly' => '8.1',
    ];

    /** Words that became keywords, so a plain function may no longer have this name. */
    public const RESERVED_FUNCTION = ['fn' => '7.4', 'match' => '8.0'];

    /** Built-in classes that always exist since the given version. */
    public const NEW_CLASSES = [
        'error' => '7.0', 'typeerror' => '7.0', 'parseerror' => '7.0', 'arithmeticerror' => '7.0', 'divisionbyzeroerror' => '7.0',
        'assertionerror' => '7.0', 'argumentcounterror' => '7.1', 'weakreference' => '7.4', 'attribute' => '8.0', 'stringable' => '8.0',
        'weakmap' => '8.0', 'valueerror' => '8.0', 'unhandledmatcherror' => '8.0', 'fiber' => '8.1', 'fibererror' => '8.1',
        'returntypewillchange' => '8.1', 'unitenum' => '8.1', 'backedenum' => '8.1', 'allowdynamicproperties' => '8.2',
        'sensitiveparameter' => '8.2', 'override' => '8.3', 'deprecated' => '8.4', 'roundingmode' => '8.4', 'nodiscard' => '8.5',
    ];

    /** Built-in functions (core, standard, mbstring) that appeared since 7.0; the same name in the project cannot be declared again. */
    public const NEW_FUNCTIONS = [
        'intdiv' => '7.0', 'random_bytes' => '7.0', 'random_int' => '7.0', 'error_clear_last' => '7.0', 'preg_replace_callback_array' => '7.0',
        'get_resources' => '7.0', 'gc_mem_caches' => '7.0', 'is_iterable' => '7.1', 'session_gc' => '7.1', 'session_create_id' => '7.1',
        'mb_ord' => '7.2', 'mb_chr' => '7.2', 'mb_scrub' => '7.2', 'spl_object_id' => '7.2', 'stream_isatty' => '7.2',
        'array_key_first' => '7.3', 'array_key_last' => '7.3', 'is_countable' => '7.3', 'hrtime' => '7.3', 'net_get_interfaces' => '7.3',
        'mb_str_split' => '7.4', 'password_algos' => '7.4', 'get_mangled_object_vars' => '7.4', 'str_contains' => '8.0', 'str_starts_with' => '8.0',
        'str_ends_with' => '8.0', 'get_debug_type' => '8.0', 'fdiv' => '8.0', 'get_resource_id' => '8.0', 'preg_last_error_msg' => '8.0',
        'array_is_list' => '8.1', 'fsync' => '8.1', 'fdatasync' => '8.1', 'enum_exists' => '8.1', 'memory_reset_peak_usage' => '8.2',
        'ini_parse_quantity' => '8.2', 'json_validate' => '8.3', 'mb_str_pad' => '8.3', 'str_increment' => '8.3', 'str_decrement' => '8.3',
        'array_find' => '8.4', 'array_find_key' => '8.4', 'array_any' => '8.4', 'array_all' => '8.4', 'mb_trim' => '8.4', 'mb_ltrim' => '8.4',
        'mb_rtrim' => '8.4', 'mb_ucfirst' => '8.4', 'mb_lcfirst' => '8.4', 'fpow' => '8.4', 'array_first' => '8.5', 'array_last' => '8.5',
        'get_error_handler' => '8.5', 'get_exception_handler' => '8.5',
    ];

    /** Settings that no longer exist; ini_set() on them does nothing and returns false. */
    public const INI = [
        'register_globals' => '5.4', 'register_long_arrays' => '5.4', 'magic_quotes_gpc' => '5.4', 'magic_quotes_runtime' => '5.4',
        'magic_quotes_sybase' => '5.4', 'safe_mode' => '5.4', 'allow_call_time_pass_reference' => '5.4', 'zend.ze1_compatibility_mode' => '5.3',
        'session.bug_compat_42' => '5.4', 'session.bug_compat_warn' => '5.4', 'asp_tags' => '7.0', 'always_populate_raw_post_data' => '7.0',
        'session.entropy_file' => '7.1', 'session.entropy_length' => '7.1', 'session.hash_function' => '7.1', 'session.hash_bits_per_character' => '7.1',
        'mbstring.func_overload' => '8.0', 'track_errors' => '8.0', 'assert.quiet_eval' => '8.0', 'log_errors_max_len' => '8.0',
    ];

    /** Built-in functions that take a function name as a string. */
    public const CALLBACK_TAKERS = [
        'array_map', 'array_walk', 'array_walk_recursive', 'array_filter', 'array_reduce', 'call_user_func', 'call_user_func_array',
        'usort', 'uasort', 'uksort', 'preg_replace_callback', 'ob_start', 'register_shutdown_function', 'is_callable',
    ];

    /** Interfaces whose methods need a return type or #[ReturnTypeWillChange] since 8.1. */
    public const TYPED_METHODS = [
        'arrayaccess' => ['offsetexists' => 'bool', 'offsetget' => 'mixed', 'offsetset' => 'void', 'offsetunset' => 'void'],
        'iterator' => ['current' => 'mixed', 'key' => 'mixed', 'next' => 'void', 'rewind' => 'void', 'valid' => 'bool'],
        'iteratoraggregate' => ['getiterator' => 'Traversable'],
        'countable' => ['count' => 'int'],
        'jsonserializable' => ['jsonserialize' => 'mixed'],
        'sessionhandlerinterface' => ['open' => 'bool', 'close' => 'bool', 'read' => 'string|false', 'write' => 'bool', 'destroy' => 'bool', 'gc' => 'int|false'],
    ];
}

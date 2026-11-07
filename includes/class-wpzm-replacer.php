<?php
/**
 * Safe Recursive Search and Replace for WordPress serialized data.
 *
 * @package Marn_Easy_Migrate
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class WPZM_Replacer
 */
class WPZM_Replacer {

	/**
	 * Map used to unescape MySQL string literals (as produced by mysqli_real_escape_string).
	 *
	 * @var array
	 */
	private static $sql_unescape_map = array(
		'\\\\' => '\\',
		"\\'"  => "'",
		'\\"'  => '"',
		'\\0'  => "\0",
		'\\n'  => "\n",
		'\\r'  => "\r",
		'\\Z'  => "\x1a",
		'\\t'  => "\t",
		'\\b'  => "\x08",
	);

	/**
	 * Map used to escape values back into MySQL string literals.
	 *
	 * @var array
	 */
	private static $sql_escape_map = array(
		'\\'   => '\\\\',
		"'"    => "\\'",
		'"'    => '\\"',
		"\0"   => '\\0',
		"\n"   => '\\n',
		"\r"   => '\\r',
		"\x1a" => '\\Z',
	);

	/**
	 * Perform search and replace on mixed data types (string, array, object, serialized data).
	 *
	 * Serialized strings are rewritten token by token (never unserialized), so string
	 * lengths are always recalculated and no PHP objects are ever instantiated.
	 *
	 * @param string|array|object $data    Target data to replace.
	 * @param string|array        $search  Search term or array of search terms.
	 * @param string|array        $replace Replacement string or array of replacements.
	 * @return mixed Replaced data.
	 */
	public static function replace( $data, $search, $replace ) {
		if ( empty( $search ) ) {
			return $data;
		}

		if ( is_string( $data ) ) {
			// Serialized data: rewrite lengths safely without unserialize().
			if ( self::is_serialized( $data ) ) {
				$replaced = self::replace_in_serialized( $data, $search, $replace );
				if ( null !== $replaced ) {
					return $replaced;
				}
				return $data;
			}

			// JSON data: only re-encode when something actually changed, to keep original formatting.
			if ( ( str_starts_with( $data, '{' ) && str_ends_with( $data, '}' ) ) ||
				( str_starts_with( $data, '[' ) && str_ends_with( $data, ']' ) ) ) {
				$json = json_decode( $data, true );
				if ( null !== $json && JSON_ERROR_NONE === json_last_error() ) {
					$replaced = self::replace( $json, $search, $replace );
					if ( $replaced === $json ) {
						return $data;
					}
					return wp_json_encode( $replaced, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
				}
			}

			// Plain string replacement.
			return str_replace( $search, $replace, $data );
		}

		if ( is_array( $data ) ) {
			$new_array = array();
			foreach ( $data as $key => $value ) {
				$new_key               = self::replace( $key, $search, $replace );
				$new_array[ $new_key ] = self::replace( $value, $search, $replace );
			}
			return $new_array;
		}

		return $data;
	}

	/**
	 * Replace inside a serialized string and fix every string length.
	 *
	 * @since 1.0.1
	 *
	 * @param string       $data    Serialized string.
	 * @param string|array $search  Search term(s).
	 * @param string|array $replace Replacement(s).
	 * @return string|null New serialized string, or null if the data is malformed.
	 */
	private static function replace_in_serialized( $data, $search, $replace ) {
		$out = '';
		$len = strlen( $data );
		$i   = 0;

		while ( $i < $len ) {
			$skip = strcspn( $data, 'sEOC', $i );
			$out .= substr( $data, $i, $skip );
			$i   += $skip;
			if ( $i >= $len ) {
				break;
			}

			$token = $data[ $i ];
			if ( ! preg_match( '/\G' . $token . ':(\d+):"/', $data, $m, 0, $i ) ) {
				$out .= $token;
				++$i;
				continue;
			}

			$n     = (int) $m[1];
			$start = $i + strlen( $m[0] );
			$value = substr( $data, $start, $n );
			if ( strlen( $value ) !== $n ) {
				return null;
			}

			if ( 's' === $token || 'E' === $token ) {
				if ( '";' !== substr( $data, $start + $n, 2 ) ) {
					return null;
				}
				if ( 's' === $token ) {
					$value = self::replace( $value, $search, $replace );
				}
				$out .= $token . ':' . strlen( $value ) . ':"' . $value . '";';
				$i    = $start + $n + 2;
				continue;
			}

			if ( '":' !== substr( $data, $start + $n, 2 ) ) {
				return null;
			}
			$head_end = $start + $n + 2;

			if ( 'C' === $token ) {
				if ( ! preg_match( '/\G(\d+):\{/', $data, $cm, 0, $head_end ) ) {
					return null;
				}
				$payload_end = $head_end + strlen( $cm[0] ) + (int) $cm[1] + 1;
				if ( $payload_end > $len ) {
					return null;
				}
				$out .= substr( $data, $i, $payload_end - $i );
				$i    = $payload_end;
				continue;
			}

			$out .= substr( $data, $i, $head_end - $i );
			$i    = $head_end;
		}

		return $out;
	}

	/**
	 * Check if a value is serialized without risking PHP notice.
	 *
	 * @param mixed $data Data to check.
	 * @return bool
	 */
	public static function is_serialized( $data ) {
		if ( ! is_string( $data ) ) {
			return false;
		}
		$data = trim( $data );
		if ( 'N;' === $data ) {
			return true;
		}
		if ( strlen( $data ) < 4 ) {
			return false;
		}
		if ( ':' !== $data[1] ) {
			return false;
		}
		$last = substr( $data, -1 );
		if ( ';' !== $last && '}' !== $last ) {
			return false;
		}
		$token = $data[0];
		switch ( $token ) {
			case 's':
			case 'E':
				if ( '"' !== substr( $data, -2, 1 ) ) {
					return false;
				}
				// Fall through.
			case 'a':
			case 'O':
			case 'C':
				return (bool) preg_match( "/^{$token}:[0-9]+:/s", $data );
			case 'b':
			case 'i':
			case 'd':
				$pattern = "/^{$token}:[0-9.E+-]+;$/";
				return (bool) preg_match( $pattern, $data );
		}
		return false;
	}

	/**
	 * Replace in a SQL dump file line-by-line.
	 *
	 * @param string $source_file Source SQL file path.
	 * @param string $target_file Destination SQL file path.
	 * @param array  $search_arr  List of strings to search.
	 * @param array  $replace_arr List of corresponding replacement strings.
	 * @return bool
	 */
	public static function replace_in_sql_file( $source_file, $target_file, $search_arr, $replace_arr ) {
		if ( ! file_exists( $source_file ) ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle_in = fopen( $source_file, 'r' );
		if ( ! $handle_in ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle_out = fopen( $target_file, 'w' );
		if ( ! $handle_out ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $handle_in );
			return false;
		}

		$write_ok = true;
		while ( ! feof( $handle_in ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$line = fgets( $handle_in );
			if ( false === $line ) {
				break;
			}

			if ( str_starts_with( $line, 'INSERT INTO ' ) ) {
				$needs_replace = false;
				foreach ( $search_arr as $term ) {
					if ( '' !== $term && false !== strpos( $line, $term ) ) {
						$needs_replace = true;
						break;
					}
				}
				if ( $needs_replace ) {
					$line = self::replace_in_sql_line( $line, $search_arr, $replace_arr );
				}
			}

			$len = strlen( $line );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			$written = fwrite( $handle_out, $line );
			if ( false === $written || $written < $len ) {
				$write_ok = false;
				break;
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle_in );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle_out );

		return $write_ok;
	}

	/**
	 * Replace inside every single-quoted literal of one SQL line.
	 *
	 * @since 1.0.1
	 *
	 * @param string $line        SQL line.
	 * @param array  $search_arr  Search terms.
	 * @param array  $replace_arr Replacements.
	 * @return string
	 */
	private static function replace_in_sql_line( $line, $search_arr, $replace_arr ) {
		$out = '';
		$len = strlen( $line );
		$i   = 0;

		while ( $i < $len ) {
			$quote = strpos( $line, "'", $i );
			if ( false === $quote ) {
				$out .= substr( $line, $i );
				break;
			}
			$out .= substr( $line, $i, $quote - $i );

			$j = $quote + 1;
			while ( $j < $len ) {
				$j += strcspn( $line, "\\'", $j );
				if ( $j >= $len || "'" === $line[ $j ] ) {
					break;
				}
				$j += 2;
			}
			if ( $j >= $len ) {
				return $line;
			}

			$raw   = substr( $line, $quote + 1, $j - $quote - 1 );
			$value = self::replace( strtr( $raw, self::$sql_unescape_map ), $search_arr, $replace_arr );
			$out  .= "'" . strtr( $value, self::$sql_escape_map ) . "'";
			$i     = $j + 1;
		}

		return $out;
	}
}

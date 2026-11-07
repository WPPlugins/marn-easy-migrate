<?php
/**
 * Pure PHP Streaming ZIP Reader and Extractor.
 *
 * Provides high-performance, low-memory extraction of standard PKZIP and ZIP64 archives
 * without requiring the PHP 'zip' extension (ZipArchive), PclZip, or shell commands.
 *
 * Directly parses the Central Directory at the end of the ZIP file to accurately extract
 * files regardless of whether Bit 3 (streaming data descriptors) is used.
 *
 * @package Marn_Easy_Migrate
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose

/**
 * Class WPZM_Zip_Reader
 */
class WPZM_Zip_Reader {

	/**
	 * File path of the ZIP archive.
	 *
	 * @var string
	 */
	private $zip_file = '';

	/**
	 * File resource handle.
	 *
	 * @var resource|null
	 */
	private $fp = null;

	/**
	 * Total size of the ZIP file.
	 *
	 * @var int
	 */
	private $file_size = 0;

	/**
	 * Parsed Central Directory entries keyed by normalized relative path.
	 *
	 * @var array
	 */
	private $entries = array();

	/**
	 * Cache of directories already ensured to exist.
	 *
	 * @var array
	 */
	private $made_dirs = array();

	/**
	 * Constructor.
	 *
	 * @param string $zip_file Absolute path to ZIP file.
	 */
	public function __construct( $zip_file ) {
		$this->zip_file = $zip_file;
	}

	/**
	 * Safely write all bytes to a destination file handle.
	 *
	 * @param resource $fp   Destination file handle.
	 * @param string   $data Bytes to write.
	 * @return bool True if all bytes were written.
	 */
	private function write_checked( $fp, $data ) {
		$len = strlen( $data );
		if ( 0 === $len ) {
			return true;
		}
		$written = @fwrite( $fp, $data );
		return ( false !== $written && $written === $len );
	}

	/**
	 * Open the ZIP archive and parse its Central Directory.
	 *
	 * @return bool True on success, false on failure.
	 */
	public function open() {
		if ( ! is_file( $this->zip_file ) || is_link( $this->zip_file ) ) {
			return false;
		}

		$this->fp = @fopen( $this->zip_file, 'rb' );
		if ( ! $this->fp ) {
			return false;
		}

		$this->file_size = (int) filesize( $this->zip_file );
		if ( $this->file_size < 22 ) {
			$this->close();
			return false;
		}

		$parsed = $this->parse_central_directory();
		if ( $parsed ) {
			return true;
		}

		// Fallback: Check if file starts with standard local file header signature.
		fseek( $this->fp, 0 );
		$magic = fread( $this->fp, 4 );
		if ( "PK\x03\x04" === $magic ) {
			return true;
		}

		$this->close();
		return false;
	}

	/**
	 * Parse End of Central Directory (EOCD) and Central Directory records.
	 *
	 * @return bool
	 */
	private function parse_central_directory() {
		// Read up to last 65,557 bytes (22 bytes EOCD + max 65,535 bytes comment).
		$seek_size = min( $this->file_size, 65557 );
		fseek( $this->fp, $this->file_size - $seek_size );
		$buf = fread( $this->fp, $seek_size );

		$eocd_pos = strrpos( $buf, "\x50\x4b\x05\x06" );
		if ( false === $eocd_pos ) {
			return false;
		}

		$eocd_raw = substr( $buf, $eocd_pos, 22 );
		if ( strlen( $eocd_raw ) < 22 ) {
			return false;
		}

		$eocd = unpack( 'Vsig/vdisk/vcd_disk/vdisk_entries/vtotal_entries/Vcd_size/Vcd_offset/vcomment_len', $eocd_raw );
		if ( ! $eocd || 0x06054b50 !== $eocd['sig'] ) {
			return false;
		}

		$total_entries = (int) $eocd['total_entries'];
		$cd_size       = (int) $eocd['cd_size'];
		$cd_offset     = (int) $eocd['cd_offset'];
		$abs_eocd_pos  = $this->file_size - $seek_size + $eocd_pos;

		// Check for ZIP64 end of central directory locator.
		if ( $abs_eocd_pos >= 20 ) {
			fseek( $this->fp, $abs_eocd_pos - 20 );
			$loc_raw = fread( $this->fp, 20 );
			if ( strlen( $loc_raw ) === 20 ) {
				$loc = unpack( 'Vsig/Vdisk/Pz64_offset/Vdisks', $loc_raw );
				if ( $loc && 0x07064b50 === $loc['sig'] ) {
					fseek( $this->fp, $loc['z64_offset'] );
					$z64_raw = fread( $this->fp, 56 );
					if ( strlen( $z64_raw ) >= 56 ) {
						$z64 = unpack( 'Vsig/Psize/vver_made/vver_need/Vdisk/Vcd_disk/Pdisk_entries/Ptotal_entries/Pcd_size/Pcd_offset', $z64_raw );
						if ( $z64 && 0x06064b50 === $z64['sig'] ) {
							$total_entries = (int) $z64['total_entries'];
							$cd_size       = (int) $z64['cd_size'];
							$cd_offset     = (int) $z64['cd_offset'];
						}
					}
				}
			}
		}

		// Resilient CD detection: Verify if PK\x01\x02 exists at cd_offset.
		$actual_cd_offset = $cd_offset;
		if ( $cd_offset >= 0 && $cd_offset < $this->file_size ) {
			fseek( $this->fp, $cd_offset );
			$sig_check = fread( $this->fp, 4 );
			if ( "\x50\x4b\x01\x02" !== $sig_check ) {
				$search_len = min( 5 * 1024 * 1024, max( 0, $abs_eocd_pos - $cd_offset ) );
				if ( $search_len > 0 ) {
					fseek( $this->fp, $cd_offset );
					$s_buf = fread( $this->fp, $search_len );
					$found = strpos( $s_buf, "\x50\x4b\x01\x02" );
					if ( false !== $found ) {
						$actual_cd_offset = $cd_offset + $found;
					}
				}
				if ( $actual_cd_offset === $cd_offset && $abs_eocd_pos > 0 ) {
					$back_len = min( $abs_eocd_pos, 10 * 1024 * 1024 );
					fseek( $this->fp, $abs_eocd_pos - $back_len );
					$b_buf = fread( $this->fp, $back_len );
					$first = strpos( $b_buf, "\x50\x4b\x01\x02" );
					if ( false !== $first ) {
						$actual_cd_offset = $abs_eocd_pos - $back_len + $first;
					}
				}
			}
		}

		$read_len = max( 0, $abs_eocd_pos - $actual_cd_offset );
		if ( $read_len <= 0 ) {
			return false;
		}

		fseek( $this->fp, $actual_cd_offset );
		$cd_data = fread( $this->fp, $read_len );
		if ( false === $cd_data || '' === $cd_data ) {
			return false;
		}

		$ptr           = 0;
		$cd_len        = strlen( $cd_data );
		$this->entries = array();

		while ( $ptr + 46 <= $cd_len ) {
			$sig = unpack( 'Vsig', substr( $cd_data, $ptr, 4 ) );
			if ( ! $sig || 0x02014b50 !== $sig['sig'] ) {
				$next = strpos( $cd_data, "\x50\x4b\x01\x02", $ptr + 1 );
				if ( false !== $next ) {
					$ptr = $next;
					continue;
				}
				break;
			}

			$fields = unpack(
				'Vsig/vver_made/vver_need/vflag/vmethod/vtime/vdate/Vcrc/Vcomp_size/Vuncomp_size/vname_len/vextra_len/vcomment_len/vdisk_start/vinternal_attr/Vexternal_attr/Voffset',
				substr( $cd_data, $ptr, 46 )
			);

			$name_len    = (int) $fields['name_len'];
			$extra_len   = (int) $fields['extra_len'];
			$comment_len = (int) $fields['comment_len'];

			$raw_name = substr( $cd_data, $ptr + 46, $name_len );
			$extra    = substr( $cd_data, $ptr + 46 + $name_len, $extra_len );

			$norm_name    = str_replace( '\\', '/', $raw_name );
			$comp_size    = (int) $fields['comp_size'];
			$uncomp_size  = (int) $fields['uncomp_size'];
			$local_offset = (int) $fields['offset'];

			// Check Extra Field for ZIP64 values (tag 0x0001).
			if ( $extra_len >= 4 ) {
				$e_ptr = 0;
				while ( $e_ptr + 4 <= $extra_len ) {
					$tag_info = unpack( 'vtag/vsize', substr( $extra, $e_ptr, 4 ) );
					$tag      = $tag_info['tag'];
					$sz       = (int) $tag_info['size'];
					$e_ptr   += 4;

					if ( 0x0001 === $tag ) {
						$z_ptr = $e_ptr;
						if ( 0xFFFFFFFF === $uncomp_size && $z_ptr + 8 <= $extra_len ) {
							$u           = unpack( 'Puncomp', substr( $extra, $z_ptr, 8 ) );
							$uncomp_size = (int) $u['uncomp'];
							$z_ptr      += 8;
						}
						if ( 0xFFFFFFFF === $comp_size && $z_ptr + 8 <= $extra_len ) {
							$c         = unpack( 'Pcomp', substr( $extra, $z_ptr, 8 ) );
							$comp_size = (int) $c['comp'];
							$z_ptr    += 8;
						}
						if ( 0xFFFFFFFF === $local_offset && $z_ptr + 8 <= $extra_len ) {
							$o            = unpack( 'Poffset', substr( $extra, $z_ptr, 8 ) );
							$local_offset = (int) $o['offset'];
							$z_ptr       += 8;
						}
					}
					$e_ptr += $sz;
				}
			}

			$ext_attr   = isset( $fields['external_attr'] ) ? (int) $fields['external_attr'] : 0;
			$unix_mode  = ( $ext_attr >> 16 ) & 0170000;
			$is_symlink = ( 0120000 === $unix_mode );

			$entry = array(
				'name'         => $norm_name,
				'method'       => (int) $fields['method'],
				'crc'          => (int) $fields['crc'],
				'comp_size'    => $comp_size,
				'uncomp_size'  => $uncomp_size,
				'local_offset' => $local_offset,
				'is_dir'       => str_ends_with( $norm_name, '/' ),
				'is_symlink'   => $is_symlink,
			);

			$this->entries[ $norm_name ] = $entry;

			$ptr += 46 + $name_len + $extra_len + $comment_len;
		}

		// Gap and Local File Header Recovery.
		$min_cd_offset = $this->file_size;
		foreach ( $this->entries as $e ) {
			if ( $e['local_offset'] > 0 && $e['local_offset'] < $min_cd_offset ) {
				$min_cd_offset = $e['local_offset'];
			}
		}

		if ( $min_cd_offset > 0 && $min_cd_offset < $this->file_size ) {
			$this->recover_gap_entries( 0, $min_cd_offset );
		}

		return ! empty( $this->entries );
	}

	/**
	 * Get all parsed entries.
	 *
	 * @return array
	 */
	public function get_entries() {
		return $this->entries;
	}

	/**
	 * Check if an entry exists.
	 *
	 * @param string $name Relative path inside ZIP.
	 * @return bool
	 */
	public function has_entry( $name ) {
		$norm = str_replace( '\\', '/', ltrim( $name, '/' ) );
		if ( isset( $this->entries[ $norm ] ) ) {
			return true;
		}
		if ( 'database.sql' === $norm && $this->fp ) {
			fseek( $this->fp, 0 );
			$magic = fread( $this->fp, 4 );
			return ( "PK\x03\x04" === $magic );
		}
		return false;
	}

	/**
	 * Check that a ZIP entry name cannot escape the extraction folder (Zip Slip).
	 *
	 * @param string $name Entry name inside the archive.
	 * @return bool
	 */
	private function is_safe_entry_name( $name ) {
		$name = str_replace( '\\', '/', (string) $name );
		if ( '' === $name || '/' === $name[0] || false !== strpos( $name, "\0" ) || preg_match( '#^[a-zA-Z]:#', $name ) ) {
			return false;
		}
		return ! in_array( '..', explode( '/', $name ), true );
	}

	/**
	 * Extract a single entry directly to a destination file path.
	 *
	 * @param string $entry_name Relative path inside ZIP.
	 * @param string $dest_path  Absolute destination file path.
	 * @return bool
	 */
	public function extract_file( $entry_name, $dest_path ) {
		$norm = str_replace( '\\', '/', ltrim( $entry_name, '/' ) );
		if ( ! $this->is_safe_entry_name( $norm ) ) {
			return false;
		}
		if ( isset( $this->entries[ $norm ] ) ) {
			return $this->extract_by_cd_entry( $this->entries[ $norm ], $dest_path );
		}
		return $this->extract_by_local_search( $norm, $dest_path );
	}

	/**
	 * Extract an entry parsed from Central Directory.
	 *
	 * @param array  $entry     Entry metadata array.
	 * @param string $dest_path Absolute destination file path.
	 * @return bool
	 */
	private function extract_by_cd_entry( $entry, $dest_path ) {
		if ( ! empty( $entry['is_symlink'] ) ) {
			return false;
		}

		if ( $entry['is_dir'] ) {
			return function_exists( 'wpzm_mkdir_p' ) ? wpzm_mkdir_p( $dest_path ) : wp_mkdir_p( $dest_path );
		}

		if ( is_link( $dest_path ) ) {
			return false;
		}

		$parent_dir = dirname( $dest_path );
		if ( is_link( $parent_dir ) ) {
			return false;
		}
		if ( ! isset( $this->made_dirs[ $parent_dir ] ) ) {
			$dir_ok = function_exists( 'wpzm_mkdir_p' ) ? wpzm_mkdir_p( $parent_dir ) : wp_mkdir_p( $parent_dir );
			if ( ! is_dir( $parent_dir ) && ! $dir_ok ) {
				return false;
			}
			$this->made_dirs[ $parent_dir ] = true;
		}

		if ( isset( $entry['data_offset'] ) && $entry['data_offset'] > 0 ) {
			fseek( $this->fp, $entry['data_offset'] );
		} else {
			fseek( $this->fp, $entry['local_offset'] );
			$lh_raw = fread( $this->fp, 30 );
			if ( strlen( $lh_raw ) < 30 ) {
				return false;
			}

			$lh = unpack( 'Vsig/vver/vflag/vmethod/vtime/vdate/Vcrc/Vcomp/Vuncomp/vname_len/vextra_len', $lh_raw );
			if ( ! $lh || 0x04034b50 !== $lh['sig'] ) {
				return false;
			}

			$data_offset = $entry['local_offset'] + 30 + (int) $lh['name_len'] + (int) $lh['extra_len'];
			fseek( $this->fp, $data_offset );
		}

		$comp_size = $entry['comp_size'];
		$method    = $entry['method'];

		$dest_fp = @fopen( $dest_path, 'wb' );
		if ( ! $dest_fp ) {
			return false;
		}

		$success = true;

		if ( 0 === $method ) {
			if ( $comp_size > 0 ) {
				$bytes_left = $comp_size;
				while ( $bytes_left > 0 ) {
					$read_len = min( 65536, $bytes_left );
					$chunk    = fread( $this->fp, $read_len );
					if ( false === $chunk || '' === $chunk ) {
						$success = false;
						break;
					}
					$bytes_left -= strlen( $chunk );
					if ( ! $this->write_checked( $dest_fp, $chunk ) ) {
						$success = false;
						break;
					}
				}
			}
		} elseif ( 8 === $method ) {
			if ( 0 === $comp_size ) {
				if ( function_exists( 'inflate_init' ) && defined( 'ZLIB_ENCODING_RAW' ) ) {
					$ctx = @inflate_init( ZLIB_ENCODING_RAW );
					if ( $ctx ) {
						$stream_ok = false;
						while ( ! feof( $this->fp ) ) {
							$chunk = fread( $this->fp, 65536 );
							if ( false === $chunk || '' === $chunk ) {
								break;
							}
							$decomp = @inflate_add( $ctx, $chunk, ZLIB_NO_FLUSH );
							if ( false !== $decomp && '' !== $decomp ) {
								if ( ! $this->write_checked( $dest_fp, $decomp ) ) {
									$stream_ok = false;
									break;
								}
							}
							if ( ZLIB_STREAM_END === @inflate_get_status( $ctx ) ) {
								$stream_ok = true;
								break;
							}
						}
						$success = $stream_ok;
					} else {
						$success = false;
					}
				} else {
					$chunk = fread( $this->fp, 65536 );
					$dd    = strpos( $chunk, "\x50\x4b\x07\x08" );
					if ( false !== $dd ) {
						$chunk = substr( $chunk, 0, $dd );
					}
					$decomp = @gzinflate( $chunk );
					if ( false !== $decomp ) {
						$success = $this->write_checked( $dest_fp, $decomp );
					} else {
						$success = false;
					}
				}
			} elseif ( $comp_size <= 8 * 1024 * 1024 && $comp_size > 0 ) {
				$raw = fread( $this->fp, $comp_size );
				if ( false !== $raw && '' !== $raw ) {
					$decomp = @gzinflate( $raw );
					if ( false !== $decomp ) {
						$success = $this->write_checked( $dest_fp, $decomp );
					} else {
						$success = false;
					}
				} else {
					$success = false;
				}
			} else {
				if ( function_exists( 'inflate_init' ) && defined( 'ZLIB_ENCODING_RAW' ) ) {
					$ctx = @inflate_init( ZLIB_ENCODING_RAW );
					if ( $ctx ) {
						$bytes_left = $comp_size;
						while ( $bytes_left > 0 ) {
							$read_len = min( 65536, $bytes_left );
							$chunk    = fread( $this->fp, $read_len );
							if ( false === $chunk || '' === $chunk ) {
								$success = false;
								break;
							}
							$bytes_left -= strlen( $chunk );
							$decomp      = @inflate_add( $ctx, $chunk, ( 0 === $bytes_left ) ? ZLIB_FINISH : ZLIB_NO_FLUSH );
							if ( false !== $decomp && '' !== $decomp ) {
								if ( ! $this->write_checked( $dest_fp, $decomp ) ) {
									$success = false;
									break;
								}
							}
						}
					} else {
						$success = false;
					}
				} else {
					$raw    = fread( $this->fp, $comp_size );
					$decomp = @gzinflate( $raw );
					if ( false !== $decomp ) {
						$success = $this->write_checked( $dest_fp, $decomp );
					} else {
						$success = false;
					}
				}
			}
		} else {
			$success = false;
		}

		fclose( $dest_fp );

		if ( ! $success && file_exists( $dest_path ) ) {
			wp_delete_file( $dest_path );
		}

		return $success;
	}

	/**
	 * Scan local file headers between start and end offsets to recover missing entries.
	 *
	 * @param int $start_offset Starting byte offset.
	 * @param int $end_offset   Ending byte offset.
	 */
	private function recover_gap_entries( $start_offset, $end_offset ) {
		$scan_start = $start_offset;

		if ( 0 === $start_offset && $this->fp ) {
			fseek( $this->fp, 0 );
			$sig = fread( $this->fp, 4 );
			if ( "PK\x03\x04" === $sig ) {
				$lh_raw = fread( $this->fp, 26 );
				if ( strlen( $lh_raw ) >= 26 ) {
					$lh   = unpack( 'vver/vflag/vmethod/vtime/vdate/Vcrc/Vcomp/Vuncomp/vname_len/vextra_len', $lh_raw );
					$name = ( $lh['name_len'] > 0 ) ? fread( $this->fp, $lh['name_len'] ) : '';
					if ( 'database.sql' === $name ) {
						if ( $lh['comp'] > 0 ) {
							$scan_start = 30 + (int) $lh['name_len'] + (int) $lh['extra_len'] + (int) $lh['comp'];
						} else {
							$search_limit = min( $end_offset, 150 * 1024 * 1024 );
							$chunk_sz     = 2 * 1024 * 1024;
							$curr         = 0;
							while ( $curr < $search_limit ) {
								fseek( $this->fp, $curr );
								$buf = fread( $this->fp, $chunk_sz );
								if ( false === $buf || '' === $buf ) {
									break;
								}
								$found = strpos( $buf, 'package.json' );
								if ( false !== $found ) {
									$scan_start = max( 0, $curr + $found - 30 );
									break;
								}
								$curr += $chunk_sz - 64;
							}
						}
					}
				}
			}
		}

		if ( $scan_start >= $end_offset || ! $this->fp ) {
			return;
		}

		$chunk_size = 16 * 1024 * 1024;
		$cur_pos    = $scan_start;

		while ( $cur_pos < $end_offset && $this->fp ) {
			$read_len = min( $chunk_size, $end_offset - $cur_pos );
			fseek( $this->fp, $cur_pos );
			$buf = fread( $this->fp, $read_len + 65536 );
			if ( false === $buf || '' === $buf ) {
				break;
			}

			$pos     = 0;
			$buf_len = strlen( $buf );

			while ( ( $pos = strpos( $buf, "PK\x03\x04", $pos ) ) !== false ) {
				if ( $pos + 30 > $buf_len ) {
					break;
				}

				$lh        = unpack( 'vver/vflag/vmethod/vtime/vdate/Vcrc/Vcomp/Vuncomp/vname_len/vextra_len', substr( $buf, $pos + 4, 26 ) );
				$name_len  = (int) $lh['name_len'];
				$extra_len = (int) $lh['extra_len'];

				if ( $pos + 30 + $name_len > $buf_len ) {
					break;
				}

				$name      = substr( $buf, $pos + 30, $name_len );
				$norm_name = str_replace( '\\', '/', $name );

				$data_off = $cur_pos + $pos + 30 + $name_len + $extra_len;
				$comp     = (int) $lh['comp'];

				if ( ( $lh['flag'] & 0x0008 ) && 0 === $comp ) {
					$next_pk = strpos( $buf, "PK\x03\x04", $pos + 4 );
					$end_idx = ( false !== $next_pk ) ? $next_pk : $buf_len;
					$slice   = substr( $buf, $pos + 30 + $name_len + $extra_len, $end_idx - ( $pos + 30 + $name_len + $extra_len ) );
					$dd      = strpos( $slice, "PK\x07\x08" );
					$comp    = ( false !== $dd ) ? $dd : strlen( $slice );
				}

				if ( ! isset( $this->entries[ $norm_name ] ) && '' !== $norm_name ) {
					$this->entries[ $norm_name ] = array(
						'name'         => $norm_name,
						'method'       => (int) $lh['method'],
						'crc'          => (int) $lh['crc'],
						'comp_size'    => $comp,
						'uncomp_size'  => (int) $lh['uncomp'],
						'local_offset' => $cur_pos + $pos,
						'data_offset'  => $data_off,
						'is_dir'       => str_ends_with( $norm_name, '/' ),
						'flag'         => (int) $lh['flag'],
					);
				}

				$pos += 4;
			}

			$cur_pos += $read_len;
		}
	}

	/**
	 * Fast local header fallback scan to extract critical entries (database.sql, package.json).
	 *
	 * @param string $norm_name Normalized relative path.
	 * @param string $dest_path Absolute destination path.
	 * @return bool
	 */
	public function extract_by_local_search( $norm_name, $dest_path ) {
		if ( ! $this->fp ) {
			return false;
		}

		// 1. Fast path for database.sql at offset 0.
		if ( 'database.sql' === $norm_name ) {
			fseek( $this->fp, 0 );
			$raw = fread( $this->fp, 30 );
			if ( strlen( $raw ) === 30 ) {
				$lh = unpack( 'Vsig/vver/vflag/vmethod/vtime/vdate/Vcrc/Vcomp/Vuncomp/vname_len/vextra_len', $raw );
				if ( 0x04034b50 === $lh['sig'] ) {
					$name = fread( $this->fp, $lh['name_len'] );
					if ( 'database.sql' === $name ) {
						if ( $lh['extra_len'] > 0 ) {
							fread( $this->fp, $lh['extra_len'] );
						}
						$dest_dir = dirname( $dest_path );
						if ( ! is_dir( $dest_dir ) ) {
							if ( function_exists( 'wpzm_mkdir_p' ) ) {
								wpzm_mkdir_p( $dest_dir );
							} else {
								wp_mkdir_p( $dest_dir );
							}
						}
						$out = @fopen( $dest_path, 'wb' );
						if ( ! $out ) {
							return false;
						}
						$ctx     = @inflate_init( ZLIB_ENCODING_RAW );
						$success = false;
						while ( ! feof( $this->fp ) ) {
							$chunk = fread( $this->fp, 65536 );
							if ( ! $chunk ) {
								break;
							}
							$decomp = @inflate_add( $ctx, $chunk, ZLIB_NO_FLUSH );
							if ( $decomp ) {
								if ( ! $this->write_checked( $out, $decomp ) ) {
									$success = false;
									break;
								}
							}
							if ( ZLIB_STREAM_END === @inflate_get_status( $ctx ) ) {
								$success = true;
								break;
							}
						}
						fclose( $out );
						return ( $success && file_exists( $dest_path ) && filesize( $dest_path ) > 0 );
					}
				}
			}
		}

		// 2. Scan first 150MB of archive for package.json or other small metadata files.
		$scan_limit  = min( $this->file_size, 150 * 1024 * 1024 );
		$chunk_sz    = 2 * 1024 * 1024;
		$read_so_far = 0;

		while ( $read_so_far < $scan_limit ) {
			fseek( $this->fp, $read_so_far );
			$block = fread( $this->fp, $chunk_sz + 256 );
			if ( ! $block ) {
				break;
			}
			$pos = strpos( $block, $norm_name );
			if ( false !== $pos && $pos >= 30 ) {
				$lh_offset = $read_so_far + $pos - 30;
				fseek( $this->fp, $lh_offset );
				$raw = fread( $this->fp, 30 );
				$lh  = unpack( 'Vsig/vver/vflag/vmethod/vtime/vdate/Vcrc/Vcomp/Vuncomp/vname_len/vextra_len', $raw );
				if ( $lh && 0x04034b50 === $lh['sig'] ) {
					$check_name = fread( $this->fp, $lh['name_len'] );
					if ( $check_name === $norm_name ) {
						if ( $lh['extra_len'] > 0 ) {
							fread( $this->fp, $lh['extra_len'] );
						}
						$dest_dir = dirname( $dest_path );
						if ( ! is_dir( $dest_dir ) ) {
							if ( function_exists( 'wpzm_mkdir_p' ) ) {
								wpzm_mkdir_p( $dest_dir );
							} else {
								wp_mkdir_p( $dest_dir );
							}
						}
						$comp_data = fread( $this->fp, 8192 );
						$dd_pos    = strpos( $comp_data, "\x50\x4b\x07\x08" );
						if ( false !== $dd_pos ) {
							$comp_data = substr( $comp_data, 0, $dd_pos );
						}
						$decomp = @gzinflate( $comp_data );
						if ( false !== $decomp ) {
							$out = @fopen( $dest_path, 'wb' );
							if ( $out ) {
								$ok = $this->write_checked( $out, $decomp );
								fclose( $out );
								if ( ! $ok && file_exists( $dest_path ) ) {
									wp_delete_file( $dest_path );
								}
								return $ok;
							}
						}
					}
				}
			}
			$read_so_far += $chunk_sz;
		}

		return false;
	}

	/**
	 * Extract specific files by mapping entry name to absolute destination path.
	 *
	 * @param array $file_map Array of [ 'entry/name.ext' => '/dest/path/name.ext' ].
	 * @return int Number of successfully extracted files.
	 */
	public function extract_files( array $file_map ) {
		$count = 0;
		foreach ( $file_map as $entry_name => $dest_path ) {
			if ( $this->extract_file( $entry_name, $dest_path ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Extract all entries matching a prefix directly to destination base directory.
	 *
	 * @param string        $prefix            e.g. 'wp-content/'.
	 * @param string        $destination_base  e.g. dirname(WP_CONTENT_DIR).
	 * @param array         $skip_prefixes     Array of prefixes to skip.
	 * @param callable|null $progress_callback Callback fn( $done, $total ).
	 * @return int Number of successfully extracted files.
	 */
	public function extract_directory( $prefix, $destination_base, array $skip_prefixes = array(), $progress_callback = null ) {
		$matching = array();
		foreach ( $this->entries as $norm_name => $entry ) {
			if ( ! empty( $entry['is_symlink'] ) ) {
				continue;
			}
			if ( ! str_starts_with( $norm_name, $prefix ) ) {
				continue;
			}

			if ( ! $this->is_safe_entry_name( $norm_name ) ) {
				continue;
			}

			$skip = false;
			foreach ( $skip_prefixes as $skip_prefix ) {
				if ( str_starts_with( $norm_name, $skip_prefix ) ) {
					$skip = true;
					break;
				}
			}
			if ( $skip ) {
				continue;
			}

			$matching[] = $norm_name;
		}

		$destination_base = untrailingslashit( wp_normalize_path( $destination_base ) );
		$total            = count( $matching );

		if ( $total > 0 ) {
			$extracted_count = 0;
			foreach ( $matching as $norm_name ) {
				$dest_file = $destination_base . '/' . $norm_name;
				$entry     = $this->entries[ $norm_name ];

				if ( $entry['is_dir'] ) {
					if ( function_exists( 'wpzm_mkdir_p' ) ) {
						wpzm_mkdir_p( $dest_file );
					} else {
						wp_mkdir_p( $dest_file );
					}
				} else {
					$this->extract_by_cd_entry( $entry, $dest_file );
				}

				++$extracted_count;

				if ( null !== $progress_callback && ( 0 === ( $extracted_count % 100 ) || $extracted_count === $total ) ) {
					call_user_func( $progress_callback, $extracted_count, $total );
				}
			}
			return $extracted_count;
		}

		return 0;
	}

	/**
	 * Close the ZIP archive file handle.
	 */
	public function close() {
		if ( $this->fp ) {
			@fclose( $this->fp );
			$this->fp = null;
		}
	}

	/**
	 * Destructor.
	 */
	public function __destruct() {
		$this->close();
	}
}

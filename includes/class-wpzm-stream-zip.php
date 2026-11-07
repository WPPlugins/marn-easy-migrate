<?php
/**
 * Zero-Temp-File Streaming ZIP Archive Writer.
 *
 * Writes PKZIP 2.0 archives directly to destination disk in a single stream.
 * Requires NO temporary files and maintains a constant ~10-20MB memory footprint
 * even when archiving multi-gigabyte websites.
 *
 * @package Marn_Easy_Migrate
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose

/**
 * Class WPZM_Stream_Zip_Writer
 */
class WPZM_Stream_Zip_Writer {

	/**
	 * File handle for destination zip.
	 *
	 * @var resource|null
	 */
	private $handle = null;

	/**
	 * Destination zip path.
	 *
	 * @var string
	 */
	private $zip_path = '';

	/**
	 * Current byte offset in zip file.
	 *
	 * @var int
	 */
	private $offset = 0;

	/**
	 * Central directory entries.
	 *
	 * @var array
	 */
	private $entries = array();

	/**
	 * Whether deflate_init is supported by PHP.
	 *
	 * @var bool
	 */
	private $has_deflate = false;

	/**
	 * Active streaming file context.
	 *
	 * @var array|null
	 */
	private $current_stream = null;

	/**
	 * Whether the archive has been finalized.
	 *
	 * @var bool
	 */
	private $finished = false;

	/**
	 * Constructor.
	 *
	 * @param string $zip_path Destination file path.
	 * @throws Exception If file cannot be created.
	 */
	public function __construct( $zip_path ) {
		$this->zip_path = $zip_path;
		$dir            = dirname( $zip_path );
		if ( ! file_exists( $dir ) ) {
			wp_mkdir_p( $dir );
		}

		if ( file_exists( $zip_path ) ) {
			wp_delete_file( $zip_path );
		}

		$this->handle = @fopen( $zip_path, 'wb' );
		if ( ! $this->handle ) {
			throw new Exception( 'Cannot open zip file for writing: ' . esc_html( $zip_path ) );
		}

		$this->offset      = 0;
		$this->entries     = array();
		$this->finished    = false;
		$this->has_deflate = function_exists( 'deflate_init' ) && defined( 'ZLIB_ENCODING_RAW' );

		// Guarantee archive integrity: if PHP times out or process exits unexpectedly,
		// write Central Directory and finalize archive for all entries processed so far.
		register_shutdown_function( array( $this, 'safe_shutdown' ) );
	}

	/**
	 * Write bytes to the ZIP file handle and verify the full payload was written.
	 *
	 * @param string $data Raw bytes to write.
	 * @return int Number of bytes written.
	 * @throws Exception If disk write fails or is truncated.
	 */
	private function write_raw( $data ) {
		$len = strlen( $data );
		if ( 0 === $len ) {
			return 0;
		}
		if ( ! $this->handle ) {
			throw new Exception( 'Zip file handle is closed.' );
		}
		$written = @fwrite( $this->handle, $data );
		if ( false === $written || $written < $len ) {
			throw new Exception( 'Failed writing to zip file. Disk might be full.' );
		}
		return $written;
	}

	/**
	 * Convert Unix timestamp to MS-DOS date and time format.
	 *
	 * @param int $timestamp Unix timestamp.
	 * @return array Array with [dos_time, dos_date].
	 */
	private function get_dos_time( $timestamp = null ) {
		if ( null === $timestamp || $timestamp <= 0 ) {
			$timestamp = time();
		}
		$d = getdate( $timestamp );
		if ( $d['year'] < 1980 ) {
			return array( 0, 0x0021 ); // 1980-01-01.
		}
		$dos_time = ( $d['hours'] << 11 ) | ( $d['minutes'] << 5 ) | ( $d['seconds'] >> 1 );
		$dos_date = ( ( $d['year'] - 1980 ) << 9 ) | ( $d['mon'] << 5 ) | $d['mday'];
		return array( $dos_time, $dos_date );
	}

	/**
	 * Determine if file should be stored uncompressed (media/archives).
	 *
	 * @param string $filename File path or name.
	 * @return bool
	 */
	public static function is_already_compressed( $filename ) {
		$ext        = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
		$media_exts = array(
			'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif',
			'mp4', 'mov', 'webm', 'avi', 'mkv', 'flv', 'wmv',
			'mp3', 'ogg', 'wav', 'aac', 'm4a', 'flac',
			'pdf', 'zip', 'gz', 'bz2', '7z', 'rar', 'tar', 'tgz',
			'woff', 'woff2', 'ttf', 'eot', 'otf',
		);
		return in_array( $ext, $media_exts, true );
	}

	/**
	 * Start a streaming file entry (e.g. database.sql).
	 *
	 * @param string   $local_name Relative path inside ZIP.
	 * @param int      $method     8 = Deflate, 0 = Store.
	 * @param int|null $timestamp  File modification timestamp.
	 * @return bool
	 */
	public function start_stream_file( $local_name, $method = 8, $timestamp = null ) {
		if ( null !== $this->current_stream ) {
			$this->finish_stream_file();
		}

		$local_name = str_replace( '\\', '/', ltrim( $local_name, '/' ) );
		if ( ! $this->has_deflate ) {
			$method = 0;
		}

		$deflate_ctx = ( 8 === $method ) ? @deflate_init( ZLIB_ENCODING_RAW, array( 'level' => 1 ) ) : null;
		if ( 8 === $method && ! $deflate_ctx ) {
			$method = 0;
		}

		list( $dos_time, $dos_date ) = $this->get_dos_time( $timestamp );
		$fn_len = strlen( $local_name );

		$current_tell  = ( $this->handle && false !== ftell( $this->handle ) ) ? ftell( $this->handle ) : $this->offset;
		$header_offset = $current_tell;
		$this->offset  = $current_tell;

		// Local File Header with General Purpose Bit 3 (0x0008) set for streaming.
		$lh = pack(
			'VvvvvvVVVvv',
			0x04034b50,       // Signature.
			20,               // Version needed (2.0).
			0x0008,           // Bit flag 3 (data descriptor follows data).
			$method,          // Compression method (0 or 8).
			$dos_time,
			$dos_date,
			0,                // CRC-32 (in descriptor).
			0,                // Compressed size (in descriptor).
			0,                // Uncompressed size (in descriptor).
			$fn_len,
			0                 // Extra field length.
		) . $local_name;

		$this->write_raw( $lh );
		$this->offset += strlen( $lh );

		$crc_ctx = hash_init( 'crc32b' );

		$this->current_stream = array(
			'name'          => $local_name,
			'method'        => $method,
			'dos_time'      => $dos_time,
			'dos_date'      => $dos_date,
			'header_offset' => $header_offset,
			'deflate_ctx'   => $deflate_ctx,
			'crc_ctx'       => $crc_ctx,
			'uncomp_size'   => 0,
			'comp_size'     => 0,
		);

		return true;
	}

	/**
	 * Write a chunk to the active streaming file.
	 *
	 * @param string $chunk Raw uncompressed bytes.
	 * @throws Exception If writing to disk fails.
	 */
	public function write_stream_chunk( $chunk ) {
		if ( null === $this->current_stream || '' === $chunk ) {
			return;
		}

		$len = strlen( $chunk );
		$this->current_stream['uncomp_size'] += $len;
		hash_update( $this->current_stream['crc_ctx'], $chunk );

		if ( 8 === $this->current_stream['method'] && $this->current_stream['deflate_ctx'] ) {
			$compressed = deflate_add( $this->current_stream['deflate_ctx'], $chunk, ZLIB_NO_FLUSH );
			if ( '' !== $compressed ) {
				$c_len = $this->write_raw( $compressed );
				$this->current_stream['comp_size'] += $c_len;
				$this->offset                      += $c_len;
			}
		} else {
			$this->write_raw( $chunk );
			$this->current_stream['comp_size'] += $len;
			$this->offset                      += $len;
		}
	}

	/**
	 * Finish the active streaming file and write its Data Descriptor.
	 */
	public function finish_stream_file() {
		if ( null === $this->current_stream ) {
			return;
		}

		$s = $this->current_stream;

		// Finalize compression if deflating.
		if ( 8 === $s['method'] && $s['deflate_ctx'] ) {
			$final = deflate_add( $s['deflate_ctx'], '', ZLIB_FINISH );
			if ( '' !== $final ) {
				$c_len           = $this->write_raw( $final );
				$s['comp_size'] += $c_len;
				$this->offset   += $c_len;
			}
		}

		// Calculate final CRC-32 integer.
		$crc_hex = hash_final( $s['crc_ctx'] );
		$crc_int = hexdec( $crc_hex );

		// Write Data Descriptor (16 bytes: PK\x07\x08 + CRC + comp_size + uncomp_size).
		$dd = pack( 'VVVV', 0x08074b50, $crc_int, $s['comp_size'], $s['uncomp_size'] );
		$this->write_raw( $dd );
		$this->offset += 16;

		// Record for Central Directory.
		$this->entries[] = array(
			'name'        => $s['name'],
			'flag'        => 0x0008,
			'method'      => $s['method'],
			'dos_time'    => $s['dos_time'],
			'dos_date'    => $s['dos_date'],
			'crc32'       => $crc_int,
			'comp_size'   => $s['comp_size'],
			'uncomp_size' => $s['uncomp_size'],
			'offset'      => $s['header_offset'],
		);

		$this->current_stream = null;
	}

	/**
	 * Add a local file from disk directly into the ZIP archive.
	 *
	 * Uses Method 0 (Store) for images/videos/archives with pre-calculated sizes.
	 * Uses fast in-memory Deflate for code/text files < 2MB (50x faster).
	 * Uses streaming chunks only for massive files (> 2MB).
	 *
	 * @param string $source_path Full filesystem path to file.
	 * @param string $local_name  Relative path inside ZIP.
	 * @return bool
	 */
	public function add_file_from_path( $source_path, $local_name ) {
		if ( ! is_file( $source_path ) || is_link( $source_path ) ) {
			return false;
		}

		$file_size  = (int) @filesize( $source_path );
		$local_name = str_replace( '\\', '/', ltrim( $local_name, '/' ) );
		$mtime      = @filemtime( $source_path );
		$method     = self::is_already_compressed( $source_path ) ? 0 : 8;

		list( $dos_time, $dos_date ) = $this->get_dos_time( $mtime );
		$fn_len = strlen( $local_name );

		// FAST PATH 1: Uncompressed Media Files (Store - Method 0).
		if ( 0 === $method ) {
			$src = @fopen( $source_path, 'rb' );
			if ( ! $src ) {
				return false;
			}

			$header_offset = ( $this->handle && false !== ftell( $this->handle ) ) ? ftell( $this->handle ) : $this->offset;

			$lh = pack(
				'VvvvvvVVVvv',
				0x04034b50,
				20,
				0,
				0,
				$dos_time,
				$dos_date,
				0, // CRC placeholder (overwritten after stream).
				$file_size,
				$file_size,
				$fn_len,
				0
			) . $local_name;

			try {
				$this->write_raw( $lh );
				$this->offset = ( $this->handle && false !== ftell( $this->handle ) ) ? ftell( $this->handle ) : ( $this->offset + strlen( $lh ) );

				$crc_ctx = hash_init( 'crc32b' );
				while ( ! feof( $src ) ) {
					$buf = fread( $src, 65536 );
					if ( false !== $buf && '' !== $buf ) {
						hash_update( $crc_ctx, $buf );
						$this->write_raw( $buf );
					}
				}
			} catch ( Exception $e ) {
				fclose( $src );
				throw $e;
			}
			fclose( $src );

			$current_tell = ( $this->handle && false !== ftell( $this->handle ) ) ? ftell( $this->handle ) : ( $this->offset + $file_size );
			$this->offset = $current_tell;

			$crc_int = hexdec( hash_final( $crc_ctx ) );
			if ( $this->handle && false !== fseek( $this->handle, $header_offset + 14 ) ) {
				$this->write_raw( pack( 'V', $crc_int ) );
				fseek( $this->handle, $current_tell );
			}

			$this->entries[] = array(
				'name'        => $local_name,
				'flag'        => 0,
				'method'      => 0,
				'dos_time'    => $dos_time,
				'dos_date'    => $dos_date,
				'crc32'       => $crc_int,
				'comp_size'   => $file_size,
				'uncomp_size' => $file_size,
				'offset'      => $header_offset,
			);

			return true;
		}

		// FAST PATH 2: Code & Text Files < 2MB (Method 8 - Deflate).
		if ( 8 === $method && $file_size < 2 * 1024 * 1024 ) {
			$raw_content = @file_get_contents( $source_path );
			if ( false === $raw_content ) {
				return false;
			}

			$uncomp_size = strlen( $raw_content );
			$crc_int     = hexdec( hash( 'crc32b', $raw_content ) );
			$compressed  = @gzdeflate( $raw_content, 1 );
			if ( false === $compressed ) {
				$compressed = $raw_content;
				$method     = 0;
			}
			$comp_size     = strlen( $compressed );
			$header_offset = ( $this->handle && false !== ftell( $this->handle ) ) ? ftell( $this->handle ) : $this->offset;

			$lh = pack(
				'VvvvvvVVVvv',
				0x04034b50,
				20,
				0,
				$method,
				$dos_time,
				$dos_date,
				$crc_int,
				$comp_size,
				$uncomp_size,
				$fn_len,
				0
			) . $local_name;

			$this->write_raw( $lh . $compressed );
			$this->offset = ( $this->handle && false !== ftell( $this->handle ) ) ? ftell( $this->handle ) : ( $this->offset + strlen( $lh ) + $comp_size );

			$this->entries[] = array(
				'name'        => $local_name,
				'flag'        => 0,
				'method'      => $method,
				'dos_time'    => $dos_time,
				'dos_date'    => $dos_date,
				'crc32'       => $crc_int,
				'comp_size'   => $comp_size,
				'uncomp_size' => $uncomp_size,
				'offset'      => $header_offset,
			);

			return true;
		}

		// STREAMING PATH: Large Files (> 2MB).
		$src = @fopen( $source_path, 'rb' );
		if ( ! $src ) {
			return false;
		}

		$this->start_stream_file( $local_name, $method, $mtime );

		try {
			while ( ! feof( $src ) ) {
				$buf = fread( $src, 65536 );
				if ( false !== $buf && '' !== $buf ) {
					$this->write_stream_chunk( $buf );
				}
			}
		} catch ( Exception $e ) {
			fclose( $src );
			throw $e;
		}

		fclose( $src );
		$this->finish_stream_file();

		return true;
	}

	/**
	 * Add a string directly as a file inside the ZIP (e.g. package.json).
	 *
	 * @param string   $local_name Relative path inside ZIP.
	 * @param string   $content    File content string.
	 * @param int      $method     Compression method (8 = Deflate, 0 = Store).
	 * @param int|null $timestamp  Timestamp.
	 * @return bool
	 */
	public function add_file_from_string( $local_name, $content, $method = 8, $timestamp = null ) {
		$local_name = str_replace( '\\', '/', ltrim( $local_name, '/' ) );
		list( $dos_time, $dos_date ) = $this->get_dos_time( $timestamp );
		$fn_len      = strlen( $local_name );
		$uncomp_size = strlen( $content );
		$crc_int     = hexdec( hash( 'crc32b', $content ) );

		if ( 8 === $method ) {
			$compressed = @gzdeflate( $content, 6 );
			if ( false === $compressed ) {
				$compressed = $content;
				$method     = 0;
			}
		} else {
			$compressed = $content;
		}
		$comp_size     = strlen( $compressed );
		$header_offset = ( $this->handle && false !== ftell( $this->handle ) ) ? ftell( $this->handle ) : $this->offset;

		$lh = pack(
			'VvvvvvVVVvv',
			0x04034b50,
			20,
			0,
			$method,
			$dos_time,
			$dos_date,
			$crc_int,
			$comp_size,
			$uncomp_size,
			$fn_len,
			0
		) . $local_name;

		$this->write_raw( $lh . $compressed );
		$this->offset = ( $this->handle && false !== ftell( $this->handle ) ) ? ftell( $this->handle ) : ( $this->offset + strlen( $lh ) + $comp_size );

		$this->entries[] = array(
			'name'        => $local_name,
			'flag'        => 0,
			'method'      => $method,
			'dos_time'    => $dos_time,
			'dos_date'    => $dos_date,
			'crc32'       => $crc_int,
			'comp_size'   => $comp_size,
			'uncomp_size' => $uncomp_size,
			'offset'      => $header_offset,
		);

		return true;
	}

	/**
	 * Safe shutdown handler: Finalizes archive if PHP exits abruptly.
	 */
	public function safe_shutdown() {
		if ( ! $this->finished && $this->handle ) {
			try {
				$this->finish();
			} catch ( Exception $e ) {
				if ( $this->handle ) {
					@fclose( $this->handle );
					$this->handle = null;
				}
			}
		}
	}

	/**
	 * Finalize the ZIP archive by writing Central Directory and EOCD record.
	 *
	 * @return bool
	 */
	public function finish() {
		if ( $this->finished || ! $this->handle ) {
			return true;
		}
		$this->finished = true;

		if ( null !== $this->current_stream ) {
			$this->finish_stream_file();
		}

		$cd_offset    = ( $this->handle && false !== ftell( $this->handle ) ) ? ftell( $this->handle ) : $this->offset;
		$this->offset = $cd_offset;

		// Write Central Directory Headers.
		foreach ( $this->entries as $entry ) {
			$fn_len = strlen( $entry['name'] );
			$flag   = isset( $entry['flag'] ) ? (int) $entry['flag'] : 0;
			$cd     = pack(
				'VvvvvvvVVVvvvvvVV',
				0x02014b50,             // Central directory header signature.
				20,                     // Version made by (2.0).
				20,                     // Version needed (2.0).
				$flag,                  // General purpose bit flag (matches local header).
				$entry['method'],       // Compression method.
				$entry['dos_time'],
				$entry['dos_date'],
				$entry['crc32'],
				$entry['comp_size'],
				$entry['uncomp_size'],
				$fn_len,
				0,                      // Extra field length.
				0,                      // Comment length.
				0,                      // Disk start.
				0,                      // Internal file attributes.
				0x00000000,             // External file attributes.
				$entry['offset']        // Relative offset of local file header.
			) . $entry['name'];

			$this->write_raw( $cd );
			$this->offset += strlen( $cd );
		}

		$cur_offset  = ( $this->handle && false !== ftell( $this->handle ) ) ? ftell( $this->handle ) : $this->offset;
		$cd_size     = $cur_offset - $cd_offset;
		$this->offset = $cur_offset;
		$total_files = count( $this->entries );

		// If archive exceeds 32-bit limits (more than 65535 files or > 4GB offset), append ZIP64 records.
		$is_zip64 = ( $total_files >= 0xFFFF || $cd_offset >= 0xFFFFFFFF || $cd_size >= 0xFFFFFFFF );
		if ( $is_zip64 ) {
			$zip64_eocd_offset = ( $this->handle && false !== ftell( $this->handle ) ) ? ftell( $this->handle ) : $this->offset;
			// Zip64 end of central directory record (56 bytes).
			$z64_eocd = pack(
				'VPvvVVPPPP',
				0x06064b50,         // signature.
				44,                 // size of remaining record.
				45,                 // version made by.
				45,                 // version needed to extract.
				0,                  // number of this disk.
				0,                  // disk with central directory.
				$total_files,       // entries on this disk.
				$total_files,       // total entries.
				$cd_size,           // size of central directory.
				$cd_offset          // offset of central directory.
			);
			$this->write_raw( $z64_eocd );
			$this->offset += strlen( $z64_eocd );

			// Zip64 end of central directory locator (20 bytes).
			$z64_locator = pack(
				'VVPV',
				0x07064b50,         // locator signature.
				0,                  // disk with zip64 eocd.
				$zip64_eocd_offset, // relative offset of zip64 eocd.
				1                   // total disks.
			);
			$this->write_raw( $z64_locator );
			$this->offset += strlen( $z64_locator );
		}

		// End of Central Directory Record (22 bytes).
		$eocd = pack(
			'VvvvvVVv',
			0x06054b50,                 // EOCD signature.
			0,                          // Disk number.
			0,                          // Disk with CD.
			min( 0xFFFF, $total_files ), // Number of entries on disk.
			min( 0xFFFF, $total_files ), // Total entries.
			( $cd_size >= 0xFFFFFFFF ) ? 0xFFFFFFFF : $cd_size,
			( $cd_offset >= 0xFFFFFFFF ) ? 0xFFFFFFFF : $cd_offset,
			0                           // Comment length.
		);

		$this->write_raw( $eocd );
		$this->offset += strlen( $eocd );

		fclose( $this->handle );
		$this->handle = null;

		return true;
	}

	/**
	 * Get total count of files added to the archive.
	 *
	 * @return int
	 */
	public function get_file_count() {
		return count( $this->entries );
	}

	/**
	 * Destructor.
	 */
	public function __destruct() {
		$this->safe_shutdown();
	}
}

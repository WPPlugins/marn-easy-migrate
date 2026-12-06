/**
 * Marn Easy Migrate Admin Scripts.
 */

/* global jQuery, wpzmVars */
jQuery( document ).ready( function ( $ ) {
	'use strict';

	// Relocate any WordPress notices that might get inserted inside the brand bar.
	function wpzmRelocateNotices() {
		var $notices = $( '.wpzm-brand-bar' ).find( '.notice, .updated, .error, .update-nag' );
		if ( $notices.length ) {
			$notices.insertBefore( '.wpzm-brand-bar' );
		}
	}
	wpzmRelocateNotices();
	setTimeout( wpzmRelocateNotices, 400 );

	// 1. Search and Replace Rows logic.
	$( '#wpzm-add-sr' ).on( 'click', function () {
		// Clone the server-rendered (translated) first row instead of building HTML strings.
		var $row = $( '#wpzm-sr-rows .wpzm-sr-row' ).first().clone();
		$row.find( 'input' ).val( '' );
		$row.find( '.wpzm-btn-remove-sr' ).show();
		$( '#wpzm-sr-rows' ).append( $row );
	} );

	$( document ).on( 'click', '.wpzm-btn-remove-sr', function () {
		$( this ).closest( '.wpzm-sr-row' ).remove();
	} );

	// 2. Advanced Accordion toggle.
	$( '#wpzm-toggle-advanced' ).on( 'click', function () {
		var $accordion = $( this ).closest( '.wpzm-accordion' );
		$accordion.toggleClass( 'is-open' );
		$( '#wpzm-advanced-content' ).slideToggle( 200 );
	} );

	// Helper to show modal.
	function showModal( title, statusText, progress ) {
		$( '#wpzm-modal .wpzm-modal-header' ).show();
		$( '#wpzm-modal-title' ).text( title );
		$( '#wpzm-modal-status' ).text( statusText );
		$( '#wpzm-modal-progress-section' ).show();
		$( '#wpzm-modal-limit-section' ).hide();
		$( '#wpzm-modal-success-box' ).hide();
		$( '#wpzm-modal-restore-success-box' ).hide();
		$( '#wpzm-modal-reload-btn' ).hide();
		$( '#wpzm-modal-download-btn' ).hide();
		$( '#wpzm-modal-backups-btn' ).hide();
		$( '#wpzm-progress-bar' ).css( 'background', 'linear-gradient(135deg, #059669 0%, #10b981 100%)' ).css( 'width', ( progress || 10 ) + '%' );
		$( '#wpzm-modal-close-btn' ).off( 'click' ).on( 'click', function () {
			closeModal();
		} );
		$( '#wpzm-modal-footer' ).hide();
		$( '#wpzm-modal' ).fadeIn( 180 );
	}

	function showLimitExceededModal() {
		$( '#wpzm-modal .wpzm-modal-header' ).hide();
		$( '#wpzm-modal-progress-section' ).hide();
		$( '#wpzm-modal-success-box' ).hide();
		$( '#wpzm-modal-restore-success-box' ).hide();
		$( '#wpzm-modal-footer' ).hide();
		$( '#wpzm-modal-limit-section' ).show();
		$( '#wpzm-modal' ).fadeIn( 180 );
	}

	function updateModal( statusText, progress ) {
		$( '#wpzm-modal-status' ).text( statusText );
		if ( typeof progress !== 'undefined' ) {
			$( '#wpzm-progress-bar' ).css( 'width', progress + '%' );
		}
	}

	function extractErrorMessage( jqXHR, defaultMsg ) {
		defaultMsg = defaultMsg || wpzmVars.strings.errorOccurred || 'An error occurred while processing.';
		if ( ! jqXHR ) {
			return defaultMsg;
		}

		var raw = ( typeof jqXHR.responseText === 'string' ) ? jqXHR.responseText.trim() : '';
		if ( ! raw ) {
			return defaultMsg;
		}

		// 1. Try finding JSON object in response if notices were prepended/appended.
		var jsonStart = raw.indexOf( '{' );
		var jsonEnd   = raw.lastIndexOf( '}' );
		if ( jsonStart !== -1 && jsonEnd > jsonStart ) {
			try {
				var parsed = JSON.parse( raw.substring( jsonStart, jsonEnd + 1 ) );
				if ( parsed && parsed.data && parsed.data.message ) {
					return parsed.data.message;
				}
				if ( parsed && parsed.message ) {
					return parsed.message;
				}
			} catch ( e ) {
				// Not valid JSON in substring, continue to safe DOMParser parsing.
			}
		}

		// 2. Parse HTML error message safely via DOMParser (inert document, no script execution).
		try {
			if ( typeof DOMParser !== 'undefined' ) {
				var doc    = new DOMParser().parseFromString( raw, 'text/html' );
				var dieEl  = doc.querySelector( '.wp-die-message' );
				var dieMsg = dieEl ? ( dieEl.textContent || '' ).trim() : '';
				if ( dieMsg ) {
					return dieMsg;
				}
				var pEl  = doc.querySelector( 'p' );
				var pMsg = pEl ? ( pEl.textContent || '' ).trim() : '';
				if ( pMsg && pMsg.length > 0 && pMsg.length < 300 ) {
					return pMsg;
				}
			}
		} catch ( e ) {
			// Ignore DOM parse failure.
		}

		return defaultMsg;
	}

	function finishModal( title, statusText, isSuccess ) {
		$( '#wpzm-modal-title' ).text( title );
		$( '#wpzm-modal-status' ).text( statusText );
		$( '#wpzm-modal-progress-section' ).show();
		$( '#wpzm-modal-success-box' ).hide();
		$( '#wpzm-modal-restore-success-box' ).hide();
		$( '#wpzm-modal-reload-btn' ).hide();
		$( '#wpzm-modal-download-btn' ).hide();
		$( '#wpzm-modal-backups-btn' ).hide();
		$( '#wpzm-progress-bar' ).css( 'width', '100%' );
		if ( ! isSuccess ) {
			$( '#wpzm-progress-bar' ).css( 'background', '#dc2626' );
		} else {
			$( '#wpzm-progress-bar' ).css( 'background', 'linear-gradient(135deg, #059669 0%, #10b981 100%)' );
		}
		$( '#wpzm-modal-footer' ).show();
	}

	function finishRestoreSuccessModal( message ) {
		$( '#wpzm-modal-title' ).text( wpzmVars.strings.titleRestoreDone || 'Data restored successfully' );
		$( '#wpzm-modal-progress-section' ).hide();
		$( '#wpzm-modal-success-box' ).hide();
		$( '#wpzm-modal-download-btn' ).hide();
		$( '#wpzm-modal-backups-btn' ).hide();

		if ( message ) {
			$( '#wpzm-restore-success-subtitle' ).text( message );
		}

		$( '#wpzm-modal-restore-success-box' ).fadeIn( 200 );
		$( '#wpzm-modal-reload-btn' ).show().off( 'click' ).on( 'click', function () {
			$( this ).prop( 'disabled', true );
			$( this ).find( 'span:last' ).text( wpzmVars.strings.refreshingPage || 'Refreshing page...' );
			window.location.reload();
		} );
		$( '#wpzm-modal-close-btn' ).off( 'click' ).on( 'click', function () {
			window.location.reload();
		} );
		$( '#wpzm-modal-footer' ).show();
	}

	function finishExportModal( res, isBackupPage ) {
		$( '#wpzm-modal-title' ).text( wpzmVars.strings.titleExportDone );
		$( '#wpzm-modal-progress-section' ).hide();
		$( '#wpzm-modal-restore-success-box' ).hide();
		$( '#wpzm-modal-reload-btn' ).hide();

		$( '#wpzm-success-filename' ).text( res.filename || '-' );
		$( '#wpzm-success-filesize' ).text( res.filesize || '-' );

		if ( res.remote_uploaded && res.remote_message ) {
			$( '#wpzm-modal-success-box .wpzm-success-subtitle' ).text( res.remote_message );
		} else {
			$( '#wpzm-modal-success-box .wpzm-success-subtitle' ).text( wpzmVars.strings.backupSavedServer || 'File has been saved to server backups.' );
		}

		if ( res.download_url ) {
			$( '#wpzm-modal-download-btn' )
				.attr( 'href', res.download_url )
				.attr( 'download', res.filename || '' )
				.show();
		} else {
			$( '#wpzm-modal-download-btn' ).hide();
		}

		if ( isBackupPage ) {
			$( '#wpzm-modal-backups-btn' ).hide();
			$( '#wpzm-modal-close-btn' ).off( 'click' ).on( 'click', function () {
				window.location.reload();
			} );
		} else {
			$( '#wpzm-modal-backups-btn' ).show();
			$( '#wpzm-modal-close-btn' ).off( 'click' ).on( 'click', function () {
				closeModal();
			} );
		}

		$( '#wpzm-modal-success-box' ).fadeIn( 200 );
		$( '#wpzm-modal-footer' ).show();
	}

	function closeModal() {
		$( '#wpzm-modal' ).fadeOut( 150, function () {
			$( '#wpzm-modal .wpzm-modal-header' ).show();
			$( '#wpzm-modal-limit-section' ).hide();
			$( '#wpzm-progress-bar' ).css( 'width', '0%' );
			$( '#wpzm-modal-success-box' ).hide();
			$( '#wpzm-modal-restore-success-box' ).hide();
			$( '#wpzm-modal-reload-btn' ).hide();
			$( '#wpzm-modal-progress-section' ).show();
		} );
	}

	$( document ).on( 'click', '.wpzm-btn-modal-close', function () {
		closeModal();
	} );

	$( '#wpzm-modal' ).on( 'click', function ( e ) {
		if ( $( e.target ).is( '#wpzm-modal' ) && $( '#wpzm-modal-limit-section' ).is( ':visible' ) ) {
			closeModal();
		}
	} );

	$( '#wpzm-modal-close-btn' ).on( 'click', function () {
		closeModal();
	} );

	function pollBackgroundExport( isBackupPage ) {
		$( '#wpzm-modal-title' ).text( wpzmVars.strings.bgExportTitle || 'Backing up in background...' );
		$( '#wpzm-progress-bar' )
			.css( 'background', 'linear-gradient(135deg, #f59e0b 0%, #d97706 100%)' )
			.css( 'width', '92%' );
		$( '#wpzm-modal-status' ).text( wpzmVars.strings.bgExportStatus || 'Web connection timed out (Cloudflare 100s), but the server is still compressing files in the background.' );
		$( '#wpzm-modal-substatus' ).text( wpzmVars.strings.bgExportSubstatus || 'Monitoring file progress... You can stay on this page or click "Go to Backups List" below at any time.' );
		$( '#wpzm-modal-backups-btn' ).show();
		$( '#wpzm-modal-footer' ).show();

		var pollCount  = 0;
		var bgInterval = setInterval( function () {
			pollCount++;
			$.ajax( {
				url: wpzmVars.ajaxUrl,
				type: 'POST',
				dataType: 'json',
				data: {
					action: 'wpzm_check_export_status',
					nonce: wpzmVars.nonce
				},
				success: function ( res ) {
					if ( res && res.success && res.data ) {
						if ( 'running' === res.data.status ) {
							var sizeLabel = wpzmVars.strings.bgExportLatestSize || 'Latest file size:';
							var sizeText  = res.data.filesize ? ' (' + sizeLabel + ' ' + res.data.filesize + ')' : '';
							$( '#wpzm-modal-status' ).text( ( wpzmVars.strings.bgExportRunning || 'Server is compressing files in the background...' ) + sizeText );
						} else if ( 'done' === res.data.status ) {
							clearInterval( bgInterval );
							finishExportModal( res.data, isBackupPage );
						} else if ( pollCount > 150 ) {
							clearInterval( bgInterval );
							$( '#wpzm-modal-status' ).text( wpzmVars.strings.bgExportLongWait || 'This operation is taking longer than expected. Please check results in the "Backups" tab.' );
						}
					}
				}
			} );
		}, 3500 );

		$( '#wpzm-modal-close-btn' ).off( 'click' ).on( 'click', function () {
			clearInterval( bgInterval );
			closeModal();
		} );
	}

	// Shared chunked remote upload helper (used after Export and from Backups tab).
	function startRemoteUpload( filename, destination, exportData, isBackupPage ) {
		function uploadRemoteSlice( offset ) {
			$.ajax( {
				url: wpzmVars.ajaxUrl,
				type: 'POST',
				dataType: 'json',
				data: {
					action: 'wpzm_upload_remote',
					nonce: wpzmVars.nonce,
					destination: destination,
					file: filename,
					offset: offset
				},
				success: function ( upRes ) {
					if ( upRes && upRes.success && upRes.data ) {
						if ( upRes.data.done ) {
							if ( exportData ) {
								exportData.remote_uploaded = true;
								exportData.remote_label    = upRes.data.remote_label || '';
								exportData.remote_message  = upRes.data.remote_message || '';
								finishExportModal( exportData, isBackupPage );
							} else {
								finishModal( wpzmVars.strings.titleExportDone, upRes.data.remote_message || wpzmVars.strings.exportSuccess, true );
							}
						} else {
							var pct    = parseInt( upRes.data.percent, 10 ) || 0;
							var barPct = exportData
								? Math.min( 98, Math.max( 45, Math.round( 45 + ( pct * 0.53 ) ) ) )
								: Math.min( 98, Math.max( 5, pct ) );
							var label  = upRes.data.remote_label || destination.toUpperCase();
							var detail = ( upRes.data.uploaded_formatted && upRes.data.total_formatted )
								? ' (' + upRes.data.uploaded_formatted + ' / ' + upRes.data.total_formatted + ' — ' + pct + '%)'
								: ' (' + pct + '%)';
							updateModal( 'Uploading to ' + label + detail, barPct );
							uploadRemoteSlice( upRes.data.next_offset || 0 );
						}
					} else {
						var upErr = ( upRes && upRes.data && upRes.data.message ) ? upRes.data.message : wpzmVars.strings.errorOccurred;
						finishModal( wpzmVars.strings.titleError, upErr, false );
					}
				},
				error: function ( jqXHR ) {
					var errMsg = extractErrorMessage( jqXHR, wpzmVars.strings.errorOccurred );
					finishModal( wpzmVars.strings.titleError, errMsg, false );
				}
			} );
		}

		uploadRemoteSlice( 0 );
	}

	// 3. Export Action.
	function doExport( isBackupPage, destination ) {
		destination = destination || 'local';
		showModal( wpzmVars.strings.titleExport, wpzmVars.strings.exporting, 25 );

		var searchReplace = [];
		$( '.wpzm-sr-row' ).each( function () {
			var s = $( this ).find( '.wpzm-sr-search' ).val();
			var r = $( this ).find( '.wpzm-sr-replace' ).val();
			if ( s && s.trim() !== '' ) {
				searchReplace.push( { search: s.trim(), replace: r } );
			}
		} );

		var data = {
			action: 'wpzm_export',
			nonce: wpzmVars.nonce,
			destination: destination,
			search_replace: searchReplace,
			exclude_spam: $( '#wpzm_exclude_spam' ).is( ':checked' ) ? 1 : 0,
			exclude_revisions: $( '#wpzm_exclude_revisions' ).is( ':checked' ) ? 1 : 0,
			exclude_media: $( '#wpzm_exclude_media' ).is( ':checked' ) ? 1 : 0,
			exclude_themes: $( '#wpzm_exclude_themes' ).is( ':checked' ) ? 1 : 0,
			exclude_plugins: $( '#wpzm_exclude_plugins' ).is( ':checked' ) ? 1 : 0
		};

		var progressInterval = setInterval( function () {
			var curWidth = parseInt( $( '#wpzm-progress-bar' )[0].style.width, 10 ) || 25;
			if ( curWidth < 85 ) {
				$( '#wpzm-progress-bar' ).css( 'width', ( curWidth + 5 ) + '%' );
			}
		}, 800 );

		$.ajax( {
			url: wpzmVars.ajaxUrl,
			type: 'POST',
			dataType: 'json',
			data: data,
			success: function ( response ) {
				clearInterval( progressInterval );
				if ( response && response.success ) {
					if ( 'local' !== destination && response.data && response.data.filename ) {
						var exportData = response.data;
						updateModal( wpzmVars.strings.uploadingRemote || 'Backup created! Uploading archive to remote storage...', 45 );
						startRemoteUpload( exportData.filename, destination, exportData, isBackupPage );
					} else {
						finishExportModal( response.data, isBackupPage );
					}
				} else {
					var err = ( response && response.data && response.data.message ) ? response.data.message : wpzmVars.strings.errorOccurred;
					finishModal( wpzmVars.strings.titleError, err, false );
				}
			},
			error: function ( jqXHR ) {
				clearInterval( progressInterval );
				if ( ! jqXHR || 524 === jqXHR.status || 504 === jqXHR.status || 0 === jqXHR.status ) {
					pollBackgroundExport( isBackupPage );
				} else {
					var errMsg = extractErrorMessage( jqXHR, wpzmVars.strings.errorOccurred );
					finishModal( wpzmVars.strings.titleError, errMsg, false );
				}
			}
		} );
	}

	$( '#wpzm-btn-export-toggle' ).on( 'click', function ( e ) {
		e.preventDefault();
		e.stopPropagation();
		$( '#wpzm-export-dropdown-menu' ).toggle();
	} );

	$( document ).on( 'click', '.wpzm-export-dest-btn', function ( e ) {
		e.preventDefault();
		e.stopPropagation();
		$( '#wpzm-export-dropdown-menu' ).hide();
		var dest       = $( this ).data( 'dest' ) || 'local';
		var configured = $( this ).data( 'configured' );
		if ( 'local' !== dest && 1 !== parseInt( configured, 10 ) ) {
			window.location.href = wpzmVars.storageUrl;
			return;
		}
		doExport( false, dest );
	} );

	$( document ).on( 'click', function () {
		$( '.wpzm-dropdown-menu' ).hide();
	} );

	$( '#wpzm-create-backup-btn' ).on( 'click', function ( e ) {
		e.preventDefault();
		doExport( true, 'local' );
	} );

	$( document ).on( 'click', '.wpzm-create-first-backup-btn', function ( e ) {
		e.preventDefault();
		doExport( true, 'local' );
	} );

	// 4. Import / Upload Action.
	var $dropzone  = $( '#wpzm-dropzone' );
	var $fileInput = $( '#wpzm-file-input' );

	$fileInput.on( 'click', function ( e ) {
		e.stopPropagation();
	} );

	$( '#wpzm-import-dropdown-wrap' ).on( 'click', function ( e ) {
		e.stopPropagation();
	} );

	$( '#wpzm-btn-import-toggle' ).on( 'click', function ( e ) {
		e.preventDefault();
		e.stopPropagation();
		$( '#wpzm-import-dropdown-menu' ).toggle();
	} );

	$( '#wpzm-btn-browse-file' ).on( 'click', function ( e ) {
		e.preventDefault();
		e.stopPropagation();
		$( '#wpzm-import-dropdown-menu' ).hide();
		$fileInput.trigger( 'click' );
	} );

	$dropzone.on( 'click', function ( e ) {
		if ( $( e.target ).closest( '#wpzm-import-dropdown-wrap' ).length ) {
			return;
		}
		if ( $( '#wpzm-import-dropdown-menu' ).is( ':visible' ) ) {
			$( '#wpzm-import-dropdown-menu' ).hide();
			return;
		}
		$fileInput.trigger( 'click' );
	} );

	$dropzone.on( 'dragover dragenter', function ( e ) {
		e.preventDefault();
		e.stopPropagation();
		$dropzone.addClass( 'drag-over' );
	} );

	$dropzone.on( 'dragleave dragend drop', function ( e ) {
		e.preventDefault();
		e.stopPropagation();
		$dropzone.removeClass( 'drag-over' );
	} );

	$dropzone.on( 'drop', function ( e ) {
		var files = e.originalEvent.dataTransfer.files;
		if ( files.length > 0 ) {
			handleFileImport( files[0] );
		}
	} );

	$fileInput.on( 'change', function () {
		if ( this.files && this.files.length > 0 ) {
			handleFileImport( this.files[0] );
		}
	} );

	function handleFileImport( file ) {
		if ( ! file.name.toLowerCase().endsWith( '.zip' ) ) {
			alert( wpzmVars.strings.invalidFile );
			return;
		}

		var limitBytes = wpzmVars.maxUploadBytes;
		if ( limitBytes > 0 && file.size > limitBytes ) {
			showLimitExceededModal();
			return;
		}

		showModal( wpzmVars.strings.titleImport, wpzmVars.strings.uploading + ' 0%', 5 );

		var progressInterval = null;
		var lastReportedPct  = 42;

		function startPollingProgress() {
			if ( progressInterval ) {
				return;
			}
			progressInterval = setInterval( function () {
				$.ajax( {
					url: wpzmVars.ajaxUrl,
					type: 'POST',
					dataType: 'json',
					data: {
						action: 'wpzm_import_progress',
						nonce: wpzmVars.nonce
					},
					success: function ( res ) {
						if ( res && res.success && res.data ) {
							var stage = res.data.stage;
							var pct   = res.data.percent || lastReportedPct;
							if ( pct > lastReportedPct ) {
								lastReportedPct = pct;
							}
							var msg = res.data.message || wpzmVars.strings.extracting;
							updateModal( msg, lastReportedPct );

							if ( 'done' === stage || pct >= 100 ) {
								stopPollingProgress();
								finishRestoreSuccessModal( res.data.message || wpzmVars.strings.importSuccess );
							} else if ( 'error' === stage ) {
								stopPollingProgress();
								finishModal( wpzmVars.strings.titleImportFail, res.data.message || wpzmVars.strings.errorOccurred, false );
							}
						} else if ( lastReportedPct < 92 ) {
							lastReportedPct += 1;
							updateModal( ( wpzmVars.strings.processingData || 'Processing data...' ) + ' ' + lastReportedPct + '%', lastReportedPct );
						}
					}
				} );
			}, 750 );
		}

		function stopPollingProgress() {
			if ( progressInterval ) {
				clearInterval( progressInterval );
				progressInterval = null;
			}
		}

		var formData = new FormData();
		formData.append( 'action', 'wpzm_upload_import' );
		formData.append( 'nonce', wpzmVars.nonce );
		formData.append( 'backup_file', file );

		$.ajax( {
			url: wpzmVars.ajaxUrl,
			type: 'POST',
			data: formData,
			processData: false,
			contentType: false,
			xhr: function () {
				var xhr = new window.XMLHttpRequest();
				if ( xhr.upload ) {
					xhr.upload.addEventListener( 'progress', function ( evt ) {
						if ( evt.lengthComputable ) {
							var uploadPercent = Math.round( ( evt.loaded / evt.total ) * 100 );
							var barPercent    = Math.max( 5, Math.round( uploadPercent * 0.4 ) );
							updateModal( wpzmVars.strings.uploading + ' ' + uploadPercent + '%', barPercent );
							if ( uploadPercent >= 100 ) {
								updateModal( wpzmVars.strings.uploadDonePrep || 'Upload completed 100%! Extracting archive and preparing import...', 42 );
								startPollingProgress();
							}
						}
					}, false );
				}
				return xhr;
			},
			success: function ( response ) {
				stopPollingProgress();
				if ( response && response.success ) {
					finishRestoreSuccessModal( response.data.message || wpzmVars.strings.importSuccess );
				} else {
					var err = ( response && response.data && response.data.message ) ? response.data.message : wpzmVars.strings.errorOccurred;
					finishModal( wpzmVars.strings.titleImportFail, err, false );
				}
			},
			error: function ( jqXHR, textStatus, errorThrown ) {
				if ( ! jqXHR || 524 === jqXHR.status || 504 === jqXHR.status || 0 === jqXHR.status ) {
					startPollingProgress();
					return;
				}
				stopPollingProgress();
				var errMsg = wpzmVars.strings.errorOccurred;
				if ( 413 === jqXHR.status || 403 === jqXHR.status || '-1' === jqXHR.responseText || 500 === jqXHR.status || 400 === jqXHR.status ) {
					errMsg = wpzmVars.strings.uploadFailedHint || 'File upload failed.';
				} else if ( errorThrown ) {
					errMsg += ' (' + errorThrown + ')';
				}
				finishModal( wpzmVars.strings.titleImportFail, errMsg, false );
			}
		} );
	}

	// 5. Backups Actions (Upload to Remote / Restore / Delete).
	$( document ).on( 'click', '.wpzm-btn-upload-remote', function ( e ) {
		e.preventDefault();
		var filename = $( this ).data( 'file' );
		var dest     = $( this ).data( 'dest' );
		var label    = $( this ).data( 'label' ) || dest;
		showModal( wpzmVars.strings.titleExport, 'Uploading to ' + label + ' (0%)', 5 );
		startRemoteUpload( filename, dest, null, true );
	} );

	$( document ).on( 'click', '.wpzm-btn-restore', function ( e ) {
		e.preventDefault();
		var filename = $( this ).data( 'file' );

		if ( ! confirm( wpzmVars.strings.confirmRestore ) ) {
			return;
		}

		showModal( wpzmVars.strings.titleRestore, wpzmVars.strings.extracting + ' 10%', 10 );

		var restoreProgressInterval = null;
		var currentRestorePct       = 10;

		function startRestorePolling() {
			if ( restoreProgressInterval ) {
				return;
			}
			restoreProgressInterval = setInterval( function () {
				$.ajax( {
					url: wpzmVars.ajaxUrl,
					type: 'POST',
					dataType: 'json',
					data: {
						action: 'wpzm_import_progress',
						nonce: wpzmVars.nonce
					},
					success: function ( res ) {
						if ( res && res.success && res.data ) {
							var stage = res.data.stage;
							var pct   = res.data.percent || currentRestorePct;
							if ( pct > currentRestorePct ) {
								currentRestorePct = pct;
							}
							var msg = res.data.message || wpzmVars.strings.extracting;
							updateModal( msg, currentRestorePct );

							if ( 'done' === stage || pct >= 100 ) {
								if ( restoreProgressInterval ) {
									clearInterval( restoreProgressInterval );
									restoreProgressInterval = null;
								}
								finishRestoreSuccessModal( res.data.message || wpzmVars.strings.importSuccess );
							} else if ( 'error' === stage ) {
								if ( restoreProgressInterval ) {
									clearInterval( restoreProgressInterval );
									restoreProgressInterval = null;
								}
								finishModal( wpzmVars.strings.titleRestoreFail, res.data.message || wpzmVars.strings.errorOccurred, false );
							}
						} else if ( currentRestorePct < 92 ) {
							currentRestorePct += 1;
							updateModal( ( wpzmVars.strings.restoringSystem || 'Restoring system...' ) + ' ' + currentRestorePct + '%', currentRestorePct );
						}
					}
				} );
			}, 750 );
		}

		startRestorePolling();

		$.ajax( {
			url: wpzmVars.ajaxUrl,
			type: 'POST',
			dataType: 'json',
			data: {
				action: 'wpzm_restore_backup',
				nonce: wpzmVars.nonce,
				file: filename
			},
			success: function ( response ) {
				if ( restoreProgressInterval ) {
					clearInterval( restoreProgressInterval );
					restoreProgressInterval = null;
				}
				if ( response && response.success ) {
					finishRestoreSuccessModal( response.data.message || wpzmVars.strings.importSuccess );
				} else {
					var err = ( response && response.data && response.data.message ) ? response.data.message : wpzmVars.strings.errorOccurred;
					finishModal( wpzmVars.strings.titleRestoreFail, err, false );
				}
			},
			error: function ( jqXHR ) {
				if ( ! jqXHR || 524 === jqXHR.status || 504 === jqXHR.status || 0 === jqXHR.status ) {
					if ( ! restoreProgressInterval ) {
						startRestorePolling();
					}
				} else {
					if ( restoreProgressInterval ) {
						clearInterval( restoreProgressInterval );
						restoreProgressInterval = null;
					}
					var errMsg = extractErrorMessage( jqXHR, wpzmVars.strings.errorOccurred );
					finishModal( wpzmVars.strings.titleRestoreFail, errMsg, false );
				}
			}
		} );
	} );

	$( document ).on( 'click', '.wpzm-btn-delete', function ( e ) {
		e.preventDefault();
		var $btn     = $( this );
		var filename = $btn.data( 'file' );
		var $row     = $btn.closest( 'tr' );

		if ( ! confirm( wpzmVars.strings.confirmDelete ) ) {
			return;
		}

		$btn.prop( 'disabled', true );

		$.ajax( {
			url: wpzmVars.ajaxUrl,
			type: 'POST',
			dataType: 'json',
			data: {
				action: 'wpzm_delete_backup',
				nonce: wpzmVars.nonce,
				file: filename
			},
			success: function ( response ) {
				if ( response && response.success ) {
					$row.fadeOut( 200, function () {
						$( this ).remove();
						var remaining = $( '#wpzm-backups-tbody tr' ).length;
						if ( remaining <= 0 ) {
							window.location.reload();
						} else {
							$( '.wpzm-count-badge, .wpzm-tab-badge' ).text( remaining );
						}
					} );
				} else {
					$btn.prop( 'disabled', false );
					var err = ( response && response.data && response.data.message ) ? response.data.message : wpzmVars.strings.errorOccurred;
					alert( err );
				}
			},
			error: function () {
				$btn.prop( 'disabled', false );
				alert( wpzmVars.strings.errorOccurred );
			}
		} );
	} );

	// 6. Import from Direct URL & Remote Storage Browser.
	function runRemoteImportWithPolling( ajaxAction, payload, initialMsg ) {
		showModal( wpzmVars.strings.titleImport, initialMsg, 10 );

		var pollTimer = null;
		var lastPct   = 10;

		function startPoll() {
			if ( pollTimer ) {
				return;
			}
			pollTimer = setInterval( function () {
				$.ajax( {
					url: wpzmVars.ajaxUrl,
					type: 'POST',
					dataType: 'json',
					data: {
						action: 'wpzm_import_progress',
						nonce: wpzmVars.nonce
					},
					success: function ( res ) {
						if ( res && res.success && res.data ) {
							var stage = res.data.stage;
							var pct   = res.data.percent || lastPct;
							if ( pct > lastPct ) {
								lastPct = pct;
							}
							updateModal( res.data.message || initialMsg, lastPct );
							if ( 'done' === stage || pct >= 100 ) {
								clearInterval( pollTimer );
								pollTimer = null;
								finishRestoreSuccessModal( res.data.message || wpzmVars.strings.importSuccess );
							} else if ( 'error' === stage ) {
								clearInterval( pollTimer );
								pollTimer = null;
								finishModal( wpzmVars.strings.titleImportFail, res.data.message || wpzmVars.strings.errorOccurred, false );
							}
						}
					}
				} );
			}, 900 );
		}

		startPoll();

		payload.action = ajaxAction;
		payload.nonce  = wpzmVars.nonce;

		$.ajax( {
			url: wpzmVars.ajaxUrl,
			type: 'POST',
			dataType: 'json',
			data: payload,
			success: function ( res ) {
				if ( pollTimer ) {
					clearInterval( pollTimer );
					pollTimer = null;
				}
				if ( res && res.success ) {
					finishRestoreSuccessModal( res.data.message || wpzmVars.strings.importSuccess );
				} else {
					var err = ( res && res.data && res.data.message ) ? res.data.message : wpzmVars.strings.errorOccurred;
					finishModal( wpzmVars.strings.titleImportFail, err, false );
				}
			},
			error: function ( jqXHR ) {
				if ( ! jqXHR || 524 === jqXHR.status || 504 === jqXHR.status || 0 === jqXHR.status ) {
					startPoll();
				} else {
					if ( pollTimer ) {
						clearInterval( pollTimer );
						pollTimer = null;
					}
					finishModal( wpzmVars.strings.titleImportFail, extractErrorMessage( jqXHR, wpzmVars.strings.errorOccurred ), false );
				}
			}
		} );
	}

	$( '#wpzm-btn-import-url-open' ).on( 'click', function ( e ) {
		e.preventDefault();
		e.stopPropagation();
		$( '#wpzm-import-dropdown-menu' ).hide();
		$( '#wpzm-remote-browser-box' ).hide();
		$( '#wpzm-import-url-box' ).slideDown( 180 );
		$( '#wpzm-import-url-input' ).focus();
	} );

	$( '#wpzm-btn-start-url-import' ).on( 'click', function ( e ) {
		e.preventDefault();
		var url = ( $( '#wpzm-import-url-input' ).val() || '' ).trim();
		if ( ! url || ! /^https?:\/\/.+/i.test( url ) ) {
			alert( wpzmVars.strings.invalidUrl );
			return;
		}
		if ( ! confirm( wpzmVars.strings.confirmRemoteImport ) ) {
			return;
		}
		runRemoteImportWithPolling( 'wpzm_import_url', { url: url }, wpzmVars.strings.downloadingUrl );
	} );

	$( document ).on( 'click', '.wpzm-import-source-btn', function ( e ) {
		e.preventDefault();
		e.stopPropagation();
		$( '#wpzm-import-dropdown-menu' ).hide();

		var source     = $( this ).data( 'source' );
		var label      = $( this ).data( 'label' ) || source;
		var configured = $( this ).data( 'configured' );

		if ( 1 !== parseInt( configured, 10 ) ) {
			window.location.href = wpzmVars.storageUrl;
			return;
		}

		$( '#wpzm-import-url-box' ).hide();
		$( '#wpzm-remote-browser-title span:last' ).text( label );
		var $list = $( '#wpzm-remote-files-list' ).empty().append(
			$( '<p class="wpzm-panel-desc"></p>' ).text( wpzmVars.strings.loadingFiles )
		);
		$( '#wpzm-remote-browser-box' ).slideDown( 180 );

		$.ajax( {
			url: wpzmVars.ajaxUrl,
			type: 'POST',
			dataType: 'json',
			data: {
				action: 'wpzm_storage_list_files',
				nonce: wpzmVars.nonce,
				provider: source
			},
			success: function ( res ) {
				$list.empty();
				if ( ! res || ! res.success ) {
					var err = ( res && res.data && res.data.message ) ? res.data.message : wpzmVars.strings.errorOccurred;
					$list.append( $( '<p class="wpzm-msg-error"></p>' ).text( err ) );
					return;
				}
				var files = ( res.data && res.data.files ) ? res.data.files : [];
				if ( ! files.length ) {
					$list.append( $( '<p class="wpzm-panel-desc"></p>' ).text( wpzmVars.strings.noRemoteFiles ) );
					return;
				}
				files.forEach( function ( f ) {
					var remoteKey = f.remote_id || f.name;
					var $row      = $( '<div class="wpzm-remote-file-row"></div>' );
					var $info     = $( '<div class="wpzm-remote-file-meta"></div>' )
						.append( $( '<strong></strong>' ).text( f.name ) )
						.append( $( '<span></span>' ).text( ( f.size || '-' ) + ' • ' + ( f.date || '-' ) ) );
					var $btn      = $( '<button type="button" class="button button-small wpzm-btn-primary wpzm-btn-remote-restore"></button>' )
						.text( wpzmVars.strings.restoreBtn )
						.data( 'provider', source )
						.data( 'remote-file', remoteKey );
					$row.append( $info ).append( $btn );
					$list.append( $row );
				} );
			},
			error: function () {
				$list.empty().append( $( '<p class="wpzm-msg-error"></p>' ).text( wpzmVars.strings.errorOccurred ) );
			}
		} );
	} );

	$( '#wpzm-remote-browser-close' ).on( 'click', function () {
		$( '#wpzm-remote-browser-box' ).slideUp( 150 );
	} );

	$( document ).on( 'click', '.wpzm-btn-remote-restore', function ( e ) {
		e.preventDefault();
		var provider   = $( this ).data( 'provider' );
		var remoteFile = $( this ).data( 'remote-file' );
		if ( ! confirm( wpzmVars.strings.confirmRemoteImport ) ) {
			return;
		}
		runRemoteImportWithPolling(
			'wpzm_storage_import',
			{ provider: provider, remote_file: remoteFile },
			wpzmVars.strings.downloadingRemote
		);
	} );

	// 7. Storage Settings Page (Save & Test Connection).
	$( '.wpzm-storage-form' ).on( 'submit', function ( e ) {
		e.preventDefault();
		var $form    = $( this );
		var provider = $form.data( 'provider' );
		var $msg     = $form.find( '.wpzm-inline-msg' ).removeClass( 'is-error is-success' ).text( wpzmVars.strings.saving );

		var formData = $form.serialize() + '&action=wpzm_save_storage&nonce=' + encodeURIComponent( wpzmVars.nonce ) + '&provider=' + encodeURIComponent( provider );
		$.post( wpzmVars.ajaxUrl, formData, function ( res ) {
			if ( res && res.success ) {
				$msg.addClass( 'is-success' ).text( res.data.message || 'Saved.' );
				setTimeout( function () {
					window.location.reload();
				}, 700 );
			} else {
				var err = ( res && res.data && res.data.message ) ? res.data.message : wpzmVars.strings.errorOccurred;
				$msg.addClass( 'is-error' ).text( err );
			}
		}, 'json' ).fail( function () {
			$msg.addClass( 'is-error' ).text( wpzmVars.strings.errorOccurred );
		} );
	} );

	$( '.wpzm-test-storage-btn' ).on( 'click', function ( e ) {
		e.preventDefault();
		var $btn     = $( this );
		var $form    = $btn.closest( 'form' );
		var provider = $btn.data( 'provider' );
		var $msg     = $form.find( '.wpzm-inline-msg' ).removeClass( 'is-error is-success' ).text( wpzmVars.strings.testing );

		$btn.prop( 'disabled', true );
		var formData = $form.serialize() + '&action=wpzm_test_storage&nonce=' + encodeURIComponent( wpzmVars.nonce ) + '&provider=' + encodeURIComponent( provider );
		$.post( wpzmVars.ajaxUrl, formData, function ( res ) {
			$btn.prop( 'disabled', false );
			if ( res && res.success ) {
				$msg.addClass( 'is-success' ).text( res.data.message || 'Connected!' );
			} else {
				var err = ( res && res.data && res.data.message ) ? res.data.message : wpzmVars.strings.errorOccurred;
				$msg.addClass( 'is-error' ).text( err );
			}
		}, 'json' ).fail( function () {
			$btn.prop( 'disabled', false );
			$msg.addClass( 'is-error' ).text( wpzmVars.strings.errorOccurred );
		} );
	} );

	// 8. Schedule Settings Page.
	$( '#wpzm_sched_frequency' ).on( 'change', function () {
		if ( 'wpzm_weekly' === $( this ).val() ) {
			$( '#wpzm_sched_day_wrap' ).show();
		} else {
			$( '#wpzm_sched_day_wrap' ).hide();
		}
	} );

	$( '#wpzm_sched_destination' ).on( 'change', function () {
		if ( 'local' !== $( this ).val() ) {
			$( '#wpzm_sched_delete_local_wrap' ).show();
		} else {
			$( '#wpzm_sched_delete_local_wrap' ).hide();
		}
	} );

	$( '#wpzm-schedule-form' ).on( 'submit', function ( e ) {
		e.preventDefault();
		var $form = $( this );
		var $msg  = $( '#wpzm-schedule-save-msg' ).removeClass( 'is-error is-success' ).text( wpzmVars.strings.saving );

		var formData = $form.serialize() + '&action=wpzm_save_schedule&nonce=' + encodeURIComponent( wpzmVars.nonce );
		$.post( wpzmVars.ajaxUrl, formData, function ( res ) {
			if ( res && res.success ) {
				$msg.addClass( 'is-success' ).text( res.data.message || 'Saved.' );
				setTimeout( function () {
					window.location.reload();
				}, 700 );
			} else {
				var err = ( res && res.data && res.data.message ) ? res.data.message : wpzmVars.strings.errorOccurred;
				$msg.addClass( 'is-error' ).text( err );
			}
		}, 'json' ).fail( function () {
			$msg.addClass( 'is-error' ).text( wpzmVars.strings.errorOccurred );
		} );
	} );

	$( '#wpzm-run-schedule-now-btn' ).on( 'click', function ( e ) {
		e.preventDefault();
		showModal( wpzmVars.strings.titleExport, wpzmVars.strings.runningSchedule, 20 );
		var schedInterval = setInterval( function () {
			var curWidth = parseInt( $( '#wpzm-progress-bar' )[0].style.width, 10 ) || 20;
			if ( curWidth < 88 ) {
				$( '#wpzm-progress-bar' ).css( 'width', ( curWidth + 4 ) + '%' );
			}
		}, 900 );
		$.post(
			wpzmVars.ajaxUrl,
			{
				action: 'wpzm_run_schedule_now',
				nonce: wpzmVars.nonce
			},
			function ( res ) {
				clearInterval( schedInterval );
				if ( res && res.success ) {
					finishModal( wpzmVars.strings.titleExportDone, res.data.message || wpzmVars.strings.exportSuccess, true );
					$( '#wpzm-modal-close-btn' ).off( 'click' ).on( 'click', function () {
						window.location.reload();
					} );
				} else {
					var err = ( res && res.data && res.data.message ) ? res.data.message : wpzmVars.strings.errorOccurred;
					finishModal( wpzmVars.strings.titleError, err, false );
				}
			},
			'json'
		).fail( function ( jqXHR ) {
			clearInterval( schedInterval );
			if ( ! jqXHR || 524 === jqXHR.status || 504 === jqXHR.status || 0 === jqXHR.status ) {
				pollBackgroundExport( true );
			} else {
				finishModal( wpzmVars.strings.titleError, extractErrorMessage( jqXHR, wpzmVars.strings.errorOccurred ), false );
			}
		} );
	} );
} );

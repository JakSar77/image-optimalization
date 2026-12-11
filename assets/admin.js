/* global jQuery, JaksarConverter */
(function ($) {
	'use strict';

	// ----- State ------------------------------------------------------------

	let running = false;
	// Whether the server works through the queue without this tab. PHP has rendered the button accordingly.
	let background = $('#jaksar-converter-stop').is(':enabled');
	// Pause has been pressed and the server does not know yet.
	let pausing = false;
	// Rolling window of finished-item timestamps (ms since epoch), used for ETA.
	const throughput = [];
	const THROUGHPUT_WINDOW_MS = 30 * 1000;

	// ----- DOM helpers ------------------------------------------------------

	function $stat(key) { return $('[data-stat="' + key + '"]'); }

	function humanBytes(n) {
		if (!n || n < 0) return '0 B';
		const units = ['B', 'KB', 'MB', 'GB', 'TB'];
		let i = 0;
		while (n >= 1024 && i < units.length - 1) { n /= 1024; i++; }
		return n.toFixed(i === 0 ? 0 : 1) + ' ' + units[i];
	}

	function humanDuration(seconds) {
		seconds = Math.max(0, Math.round(seconds));
		if (seconds < 60)   return seconds + 's';
		if (seconds < 3600) return Math.round(seconds / 60) + 'm';
		return (seconds / 3600).toFixed(1) + 'h';
	}

	function updateStats(stats, savings) {
		if (!stats) return;

		['pending', 'processing', 'done', 'skipped', 'failed'].forEach(function (k) {
			const $s = $stat(k);
			if ($s.length) $s.text((stats[k] || 0).toLocaleString());
		});
		if (savings !== undefined) {
			$stat('savings').text(humanBytes(savings));
		}

		// Pulse dot next to Processing value when anything is actively converting.
		const processing = stats.processing || 0;
		$('[data-processing-dot]').toggle(processing > 0);
		$('.io-dashbar__cell.is-processing').each(function () {
			if (processing > 0) { this.setAttribute('data-io-active', '1'); }
			else                { this.removeAttribute('data-io-active'); }
		});

		// Progress bar
		const total    = (stats.pending || 0) + (stats.processing || 0) + (stats.done || 0) + (stats.skipped || 0) + (stats.failed || 0);
		const finished = (stats.done || 0) + (stats.skipped || 0) + (stats.failed || 0);
		if (total > 0) {
			const pct = Math.min(100, Math.round((finished / total) * 100));
			$('[data-progress-bar]').css('width', pct + '%');
		}

		// CTA state on Start button (bulk tab)
		$('#jaksar-converter-start').prop('disabled', running || pausing || (stats.pending || 0) === 0);
	}

	function updateBackground(on, pending) {
		if (running || pausing || on === background) return;
		background = on;
		$('#jaksar-converter-stop').prop('disabled', !on);
		setStatusText(on ? JaksarConverter.strings.background : (pending > 0 ? JaksarConverter.strings.queueReady : JaksarConverter.strings.idle));
	}

	function updateEta(pendingCount) {
		const $eta = $('[data-eta]');
		if (!$eta.length) return;

		// Drop timestamps older than window
		const cutoff = Date.now() - THROUGHPUT_WINDOW_MS;
		while (throughput.length && throughput[0] < cutoff) throughput.shift();

		if (!running || pendingCount <= 0 || throughput.length < 3) {
			$eta.text('');
			return;
		}
		const ratePerSec = throughput.length / (THROUGHPUT_WINDOW_MS / 1000);
		if (ratePerSec <= 0) { $eta.text(''); return; }
		const secondsLeft = pendingCount / ratePerSec;
		$eta.text((JaksarConverter.strings.etaSeconds || '%s left').replace('%s', humanDuration(secondsLeft)));
	}

	function logLine(text, kind) {
		const $log = $('#jaksar-converter-log');
		if (!$log.length) return;
		const li = $('<li>').text(text);
		if (kind) li.addClass(kind).attr('data-label', JaksarConverter.strings.kinds[kind] || kind);
		$log.prepend(li);
		const items = $log.children();
		if (items.length > 200) items.slice(200).remove();
	}

	function setCurrent(format, path) {
		const $c = $('#jaksar-converter-current');
		if (!$c.length) return;
		if (!path) { $c.hide(); return; }
		$c.show();
		$c.find('[data-current-format]').text(format.toUpperCase());
		$c.find('[data-current-file]').text(path);
	}

	function ajax(action, data) {
		return $.post(JaksarConverter.ajaxUrl, Object.assign({
			action: action,
			_wpnonce: JaksarConverter.nonce
		}, data || {}));
	}

	function setStatusText(text) {
		$('#jaksar-converter-status').text(text);
	}

	function setScannedText(added) {
		const waiting = background ? JaksarConverter.strings.background : JaksarConverter.strings.queueReady;
		setStatusText(added > 0 ? waiting : JaksarConverter.strings.allCaughtUp);
	}

	// ----- Background stats polling ----------------------------------------
	// Even when this user isn't actively running the converter, other workers
	// (CLI, cron, another tab) may be. Poll every 5s so the dashboard reflects
	// reality. Polling pauses while the tab is hidden to save server hits.

	let pollTimer = null;
	function startPolling() {
		if (pollTimer) return;
		pollTimer = setInterval(function () {
			if (document.hidden) return;
			ajax('jaksar_converter_queue_stats').done(function (resp) {
				if (resp && resp.success) {
					updateStats(resp.data.stats, resp.data.savings);
					updateEta(resp.data.stats.pending);
					updateBackground(resp.data.background === true, resp.data.stats.pending);
				}
			}).fail(function (xhr) {
				if (isDeadEnd(xhr)) {
					clearInterval(pollTimer);
					setStatusText(JaksarConverter.strings.expired);
				}
			});
		}, 5000);
	}

	// ----- Media Library scan ---------------------------------------------

	$('#jaksar-converter-scan-media').on('click', function () {
		const $btn = $(this).prop('disabled', true);
		setStatusText(JaksarConverter.strings.starting);
		ajax('jaksar_converter_enqueue_media_library', {
			only_missing: $('#jaksar-converter-only-missing').is(':checked') ? 1 : 0
		}).done(function (resp) {
			if (resp && resp.success) {
				const added = resp.data.added;
				logLine((JaksarConverter.strings.enqueuedTpl || 'Enqueued %d items.').replace('%d', added), 'info');
				updateStats(resp.data.stats);
				setScannedText(added);
			} else {
				logLine(JaksarConverter.strings.error + ((resp && resp.data && resp.data.message) || JaksarConverter.strings.unknownError), 'fail');
			}
		}).fail(function (xhr) {
			logLine(JaksarConverter.strings.error + xhr.status + ' ' + xhr.statusText, 'fail');
		}).always(function () { $btn.prop('disabled', false); });
	});

	// ----- Folder picker ----------------------------------------------------

	/**
	 * Turns an element into a tree of the folders on the server. The rest of the screen needs to know nothing about
	 * the tree, only which folders are ticked.
	 */
	function createFolderPicker( $el ) {
		if ( ! $el.length || 'function' !== typeof $.fn.jstree ) {
			return { selected: () => [] };
		}

		const isFolder = ( item ) => item && 'string' === typeof item.id && 'string' === typeof item.text;

		// jsTree makes DOM ids, selectors and object keys out of node ids, and directory names are untrusted text. So
		// jsTree numbers the nodes itself, the path only travels along as data, and nothing else is taken over.
		const toNode = ( folder ) => ( {
			text: folder.text,
			children: true === folder.children,
			data: { folder: folder.id },
		} );

		// Anything but a list (bare or inside a WordPress success response) counts as an empty level.
		const toNodes = ( response ) => {
			const list = ( response && response.data ) || response;

			return Array.isArray( list ) ? list.filter( isFolder ).map( toNode ) : [];
		};

		$el.jstree( {
			core: {
				// jsTree shows its spinner until it is handed a list, so it has to get one whatever happens.
				data( node, done ) {
					ajax( 'jaksar_converter_list_subdirs', { folder: '#' === node.id ? '#' : node.data.folder } )
						.done( ( response ) => done.call( this, toNodes( response ) ) )
						.fail( ( xhr ) => {
							logLine( JaksarConverter.strings.error + xhr.status + ' ' + xhr.statusText, 'fail' );
							done.call( this, [] );
						} );
				},
				force_text: true,
				themes: { variant: 'large' },
				// Parsing in a blob: worker never ends where a content security policy forbids such workers.
				worker: false,
			},
			// A folder stands for everything below it, but that is for the scan to know, not for the boxes to show.
			checkbox: { three_state: false },
			plugins: [ 'checkbox', 'wholerow' ],
		} );

		return {
			selected() {
				const tree = $el.jstree( true );

				return tree ? tree.get_top_checked( true ).map( ( node ) => node.data.folder ) : [];
			},
		};
	}

	const folderPicker = createFolderPicker( $( '#jaksar-converter-jstree' ) );

	$('#jaksar-converter-scan-folders').on('click', function () {
		const folders = folderPicker.selected();
		if (!folders.length) {
			alert(JaksarConverter.strings.noFoldersPicked);
			return;
		}
		const $btn = $(this).prop('disabled', true);
		setStatusText(JaksarConverter.strings.scanning);
		logLine(JaksarConverter.strings.scanning, 'info');

		ajax('jaksar_converter_scan_folders', {
			only_missing: $('#jaksar-converter-only-missing').is(':checked') ? 1 : 0,
			folders: folders
		}).done(function (resp) {
			if (resp && resp.success) {
				const msg = (JaksarConverter.strings.scannedTpl || 'Scanned %1$d files, enqueued %2$d images.')
					.replace('%1$d', resp.data.scanned).replace('%2$d', resp.data.added);
				logLine(msg, 'info');
				updateStats(resp.data.stats);
				setScannedText(resp.data.added);
			} else {
				logLine(JaksarConverter.strings.error + ((resp && resp.data && resp.data.message) || JaksarConverter.strings.unknownError), 'fail');
			}
		}).fail(function (xhr) {
			logLine(JaksarConverter.strings.error + xhr.status + ' ' + xhr.statusText, 'fail');
		}).always(function () { $btn.prop('disabled', false); });
	});

	// ----- Convert loop -----------------------------------------------------

	// Every press of Start begins a run of its own. Answers for an earlier run can still be on their way after Pause and
	// another Start, and must not set off a second loop.
	let run = 0;

	// The request of the image in work. The server finishes the image even when the tab has stopped waiting for it.
	let inFlight = null;

	// WordPress answers -1 once the page has expired, and 0 once the plugin has been switched off. Trying again does not
	// help then, only reloading the page.
	function isDeadEnd(xhr) {
		return 403 === xhr.status || (400 === xhr.status && '0' === xhr.responseText);
	}

	$('#jaksar-converter-start').on('click', function () {
		if (running || pausing) return;
		running = true;
		throughput.length = 0;
		$(this).prop('disabled', true);
		$('#jaksar-converter-stop').prop('disabled', false);
		setStatusText(JaksarConverter.strings.working);
		tick(++run, true);
	});

	function stopped(text) {
		running = false;
		run++;
		background = false;
		$('#jaksar-converter-start').prop('disabled', pausing);
		$('#jaksar-converter-stop').prop('disabled', true);
		setStatusText(text);
		setCurrent('', '');
		$('[data-eta]').text('');
	}

	// The server has to know as well, or it would go on in the background. Until it does, Start has to wait: the two
	// requests could arrive in the wrong order. Only its answer tells whether the background has stopped too. Start also
	// waits for the image that is still being converted, or the next one would be converted at the same time.
	$('#jaksar-converter-stop').on('click', function () {
		const converting = inFlight;
		pausing = true;
		stopped(JaksarConverter.strings.stopping);
		ajax('jaksar_converter_pause').done(function (resp) {
			if (resp && resp.success) {
				$.when(converting).always(function () { setStatusText(JaksarConverter.strings.stopped); });
			} else {
				pauseFailed(null, (resp && resp.data && resp.data.message) || JaksarConverter.strings.unknownError);
			}
		}).fail(function (xhr) {
			pauseFailed(xhr, xhr.status + ' ' + xhr.statusText);
		}).always(function () {
			$.when(converting).always(function () {
				pausing = false;
				$('#jaksar-converter-start').prop('disabled', false);
			});
		});
	});

	// The tab has stopped, but the server goes on in the background: Pause has to stay at hand.
	function pauseFailed(xhr, message) {
		logLine(JaksarConverter.strings.error + message, 'fail');
		if (xhr && isDeadEnd(xhr)) {
			setStatusText(JaksarConverter.strings.expired);
			return;
		}
		background = true;
		$('#jaksar-converter-stop').prop('disabled', false);
		setStatusText(JaksarConverter.strings.background);
	}

	function tick(id, first) {
		if (id !== run) return;
		inFlight = ajax('jaksar_converter_process_next', first ? { start: 1 } : {});
		inFlight.done(function (resp) {
			if (!resp || !resp.success) {
				logLine(JaksarConverter.strings.error + ((resp && resp.data && resp.data.message) || JaksarConverter.strings.unknownError), 'fail');
				setTimeout(tick, 2000, id, first);
				return;
			}

			updateStats(resp.data.stats, resp.data.savings);

			// There is nothing left, or Pause has been pressed in another tab. If it was pressed here, that is on the screen already.
			if (resp.data.idle) {
				if (id !== run) return;
				stopped(resp.data.paused ? JaksarConverter.strings.stopped : JaksarConverter.strings.idle);
				if (!resp.data.paused) logLine(JaksarConverter.strings.runDone, 'ok');
				return;
			}

			const fmt  = (resp.data.format || '').toUpperCase();
			const path = resp.data.path || '';
			const kind = { skipped: 'skip', failed: 'fail' }[resp.data.outcome] || 'ok';
			logLine(fmt + '  ' + shorten(path) + (resp.data.reason ? '  — ' + resp.data.reason : ''), kind);

			if (id !== run) return;

			throughput.push(Date.now());
			updateEta(resp.data.stats.pending);
			setCurrent(fmt, shorten(path));

			setTimeout(tick, 50, id);
		}).fail(function (xhr) {
			logLine(JaksarConverter.strings.error + xhr.status + ' ' + xhr.statusText, 'fail');
			if (id !== run) return;
			if (isDeadEnd(xhr)) {
				stopped(JaksarConverter.strings.expired);
				return;
			}
			setTimeout(tick, 2000, id, first);
		});
	}

	function shorten(path) {
		// Show last 3 path segments to keep log lines readable.
		if (!path) return '';
		const parts = path.replace(/\\/g, '/').split('/').filter(Boolean);
		return parts.length > 3 ? '…/' + parts.slice(-3).join('/') : path;
	}

	// ----- Tools: clipboard ------------------------------------------------

	$('#jaksar-converter-copy-nginx').on('click', function () {
		const $ta  = $('#jaksar-converter-nginx-snippet');
		const text = $ta.val();
		const $fb  = $('#jaksar-converter-copy-feedback');
		const done = function () { $fb.text(JaksarConverter.strings.copied); setTimeout(function () { $fb.text(''); }, 2000); };
		const fail = function () { $ta.trigger('select'); $fb.text(JaksarConverter.strings.copyHint); };
		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(text).then(done).catch(fail);
		} else {
			$ta.trigger('select');
			try { document.execCommand('copy'); done(); } catch (e) { fail(); }
		}
	});

	// ----- Queue tab actions ----------------------------------------------

	// The tab has no log, so a failure has to say so itself.
	function queueAction(action, $btn) {
		$btn.prop('disabled', true);
		ajax(action).done(function (resp) {
			if (resp && resp.success) {
				location.reload();
				return;
			}
			$btn.prop('disabled', false);
			alert(JaksarConverter.strings.error + ((resp && resp.data && resp.data.message) || JaksarConverter.strings.unknownError));
		}).fail(function (xhr) {
			$btn.prop('disabled', false);
			alert(isDeadEnd(xhr) ? JaksarConverter.strings.expired : JaksarConverter.strings.error + xhr.status + ' ' + xhr.statusText);
		});
	}

	$('#jaksar-converter-retry-failed').on('click', function () {
		queueAction('jaksar_converter_retry_failed', $(this));
	});
	$('#jaksar-converter-clear-done').on('click', function () {
		queueAction('jaksar_converter_clear_done', $(this));
	});
	$('#jaksar-converter-reset-all').on('click', function () {
		if (!confirm(JaksarConverter.strings.confirmReset)) return;
		queueAction('jaksar_converter_reset_all', $(this));
	});

	// ----- Boot ------------------------------------------------------------

	startPolling();

})(jQuery);

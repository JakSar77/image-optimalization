/* global jQuery, ImageOptim */
(function ($) {
	'use strict';

	// ----- State ------------------------------------------------------------

	let running = false;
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
		$('#image-optim-start').prop('disabled', running || (stats.pending || 0) === 0);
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
		$eta.text((ImageOptim.strings.etaSeconds || '%s left').replace('%s', humanDuration(secondsLeft)));
	}

	function logLine(text, kind) {
		const $log = $('#image-optim-log');
		if (!$log.length) return;
		const li = $('<li>').text(text);
		if (kind) li.addClass(kind).attr('data-kind', kind);
		$log.prepend(li);
		const items = $log.children();
		if (items.length > 200) items.slice(200).remove();
	}

	function setCurrent(format, path) {
		const $c = $('#image-optim-current');
		if (!$c.length) return;
		if (!path) { $c.hide(); return; }
		$c.show();
		$c.find('[data-current-format]').text(format.toUpperCase());
		$c.find('[data-current-file]').text(path);
	}

	function ajax(action, data) {
		return $.post(ImageOptim.ajaxUrl, Object.assign({
			action: action,
			_wpnonce: ImageOptim.nonce
		}, data || {}));
	}

	function setStatusText(text) {
		$('#image-optim-status').text(text);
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
			ajax('image_optim_queue_stats').done(function (resp) {
				if (resp && resp.success) {
					updateStats(resp.data.stats, resp.data.savings);
					updateEta(resp.data.stats.pending);
				}
			});
		}, 5000);
	}

	// ----- Media Library scan ---------------------------------------------

	$('#image-optim-scan-media').on('click', function () {
		const $btn = $(this).prop('disabled', true);
		setStatusText(ImageOptim.strings.starting);
		ajax('image_optim_enqueue_media_library', {
			only_missing: $('#image-optim-only-missing').is(':checked') ? 1 : 0
		}).done(function (resp) {
			if (resp && resp.success) {
				const added = resp.data.added;
				logLine((ImageOptim.strings.enqueuedTpl || 'Enqueued %d items.').replace('%d', added), 'info');
				updateStats(resp.data.stats);
				setStatusText(added > 0 ? ImageOptim.strings.queueReady : ImageOptim.strings.allCaughtUp);
			} else {
				logLine(ImageOptim.strings.error + ((resp && resp.data && resp.data.message) || 'unknown'), 'fail');
			}
		}).fail(function (xhr) {
			logLine(ImageOptim.strings.error + xhr.status + ' ' + xhr.statusText, 'fail');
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
					ajax( 'image_optim_list_subdirs', { folder: '#' === node.id ? '#' : node.data.folder } )
						.done( ( response ) => done.call( this, toNodes( response ) ) )
						.fail( () => done.call( this, [] ) );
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

	const folderPicker = createFolderPicker( $( '#image-optim-jstree' ) );

	$('#image-optim-scan-folders').on('click', function () {
		const folders = folderPicker.selected();
		if (!folders.length) {
			alert(ImageOptim.strings.noFoldersPicked);
			return;
		}
		const $btn = $(this).prop('disabled', true);
		setStatusText(ImageOptim.strings.scanning);
		logLine(ImageOptim.strings.scanning, 'info');

		ajax('image_optim_scan_folders', {
			only_missing: $('#image-optim-only-missing').is(':checked') ? 1 : 0,
			folders: folders
		}).done(function (resp) {
			if (resp && resp.success) {
				const msg = (ImageOptim.strings.scannedTpl || 'Scanned %1$d files, enqueued %2$d images.')
					.replace('%1$d', resp.data.scanned).replace('%2$d', resp.data.added);
				logLine(msg, 'info');
				updateStats(resp.data.stats);
				setStatusText(resp.data.added > 0 ? ImageOptim.strings.queueReady : ImageOptim.strings.allCaughtUp);
			} else {
				logLine(ImageOptim.strings.error + ((resp && resp.data && resp.data.message) || 'unknown'), 'fail');
			}
		}).fail(function (xhr) {
			logLine(ImageOptim.strings.error + xhr.status + ' ' + xhr.statusText, 'fail');
		}).always(function () { $btn.prop('disabled', false); });
	});

	// ----- Convert loop -----------------------------------------------------

	$('#image-optim-start').on('click', function () {
		if (running) return;
		running = true;
		throughput.length = 0;
		$(this).prop('disabled', true);
		$('#image-optim-stop').prop('disabled', false);
		setStatusText(ImageOptim.strings.working);
		tick();
	});

	$('#image-optim-stop').on('click', function () {
		running = false;
		$(this).prop('disabled', true);
		$('#image-optim-start').prop('disabled', false);
		setStatusText(ImageOptim.strings.stopped);
		setCurrent('', '');
		$('[data-eta]').text('');
	});

	function tick() {
		if (!running) return;
		ajax('image_optim_process_next').done(function (resp) {
			if (!resp || !resp.success) {
				logLine(ImageOptim.strings.error + ((resp && resp.data && resp.data.message) || 'unknown'), 'fail');
				setTimeout(tick, 2000);
				return;
			}

			updateStats(resp.data.stats, resp.data.savings);

			if (resp.data.idle) {
				running = false;
				$('#image-optim-start').prop('disabled', false);
				$('#image-optim-stop').prop('disabled', true);
				setStatusText(ImageOptim.strings.idle);
				setCurrent('', '');
				$('[data-eta]').text('');
				logLine('— done —', 'ok');
				return;
			}

			throughput.push(Date.now());
			updateEta(resp.data.stats.pending);

			const fmt  = (resp.data.format || '').toUpperCase();
			const path = resp.data.path || '';
			setCurrent(fmt, shorten(path));
			logLine(fmt + '  ' + shorten(path), 'ok');

			setTimeout(tick, 50);
		}).fail(function (xhr) {
			logLine(ImageOptim.strings.error + xhr.status + ' ' + xhr.statusText, 'fail');
			setTimeout(tick, 2000);
		});
	}

	function shorten(path) {
		// Show last 3 path segments to keep log lines readable.
		if (!path) return '';
		const parts = path.replace(/\\/g, '/').split('/').filter(Boolean);
		return parts.length > 3 ? '…/' + parts.slice(-3).join('/') : path;
	}

	// ----- Tools: clipboard ------------------------------------------------

	$('#image-optim-copy-nginx').on('click', function () {
		const $ta  = $('#image-optim-nginx-snippet');
		const text = $ta.val();
		const $fb  = $('#image-optim-copy-feedback');
		const done = function () { $fb.text(ImageOptim.strings.copied); setTimeout(function () { $fb.text(''); }, 2000); };
		const fail = function () { $ta.trigger('select'); $fb.text(ImageOptim.strings.copyHint); };
		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(text).then(done).catch(fail);
		} else {
			$ta.trigger('select');
			try { document.execCommand('copy'); done(); } catch (e) { fail(); }
		}
	});

	// ----- Queue tab actions ----------------------------------------------

	$('#image-optim-retry-failed').on('click', function () {
		ajax('image_optim_retry_failed').done(function () { location.reload(); });
	});
	$('#image-optim-clear-done').on('click', function () {
		ajax('image_optim_clear_done').done(function () { location.reload(); });
	});
	$('#image-optim-reset-all').on('click', function () {
		if (!confirm(ImageOptim.strings.confirmReset)) return;
		ajax('image_optim_reset_all').done(function () { location.reload(); });
	});

	// ----- Boot ------------------------------------------------------------

	startPolling();

})(jQuery);

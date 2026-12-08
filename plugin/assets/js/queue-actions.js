(function() {
	if (typeof lumo_ai_translator_ajax === 'undefined') {
		return;
	}

	var ajaxUrl = lumo_ai_translator_ajax.ajax_url;
	var nonce = lumo_ai_translator_ajax.nonce;
	var strings = (typeof lumoQueueTab !== 'undefined' && lumoQueueTab.strings) ? lumoQueueTab.strings : {};

	function notify(msg, type) {
		if (typeof jQuery !== 'undefined') {
			var cls = 'lumo-notification lumo-notification-' + (type || 'info');
			var el = jQuery('<div class="' + cls + '"></div>').text(msg).appendTo('body');
			setTimeout(function() {
				el.addClass('is-visible');
			}, 10);
			setTimeout(function() {
				el.removeClass('is-visible');
				setTimeout(function() {
					el.remove();
				}, 300);
			}, 5000);
		} else {
			window.alert(msg);
		}
	}

	function doAction(btn, action, confirmMsg, timeout) {
		if (confirmMsg && !window.confirm(confirmMsg)) {
			return;
		}
		var origHtml = btn.innerHTML;
		btn.disabled = true;
		btn.innerHTML = '<span class="dashicons dashicons-update lumo-spin"></span> Working...';
		var xhr = new XMLHttpRequest();
		xhr.open('POST', ajaxUrl, true);
		xhr.timeout = timeout || 60000;
		xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
		xhr.onload = function() {
			btn.disabled = false;
			btn.innerHTML = origHtml;
			try {
				var r = JSON.parse(xhr.responseText);
				if (r.success) {
					notify(r.data && r.data.message ? r.data.message : 'Done!', 'success');
					setTimeout(function() {
						window.location.reload();
					}, 1500);
				} else {
					notify('Error: ' + (r.data && r.data.message ? r.data.message : (r.data || 'Unknown')), 'error');
				}
			} catch (e) {
				notify('Invalid response from server', 'error');
			}
		};
		xhr.onerror = function() {
			btn.disabled = false;
			btn.innerHTML = origHtml;
			notify('Network error', 'error');
		};
		xhr.ontimeout = function() {
			btn.disabled = false;
			btn.innerHTML = origHtml;
			notify('Request timed out', 'error');
		};
		xhr.send('action=' + encodeURIComponent(action) + '&nonce=' + encodeURIComponent(nonce));
	}

	var _prevStats = null;
	var _pollTimer = null;
	var _reloadTimer = null;
	var _isActive = false;

	function pollStats() {
		var xhr = new XMLHttpRequest();
		xhr.open('POST', ajaxUrl, true);
		xhr.timeout = 10000;
		xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
		xhr.onload = function() {
			try {
				var r = JSON.parse(xhr.responseText);
				if (r.success && r.data && r.data.stats) {
					var s = r.data.stats;
					var el = document.getElementById('lumo-stat-total');
					if (el) {
						el.textContent = s.total;
					}
					el = document.getElementById('lumo-stat-pending');
					if (el) {
						el.textContent = s.pending;
					}
					el = document.getElementById('lumo-stat-processing');
					if (el) {
						el.textContent = s.processing;
					}
					el = document.getElementById('lumo-stat-completed');
					if (el) {
						el.textContent = s.completed;
					}
					el = document.getElementById('lumo-stat-failed');
					if (el) {
						el.textContent = s.failed;
					}

					var nowActive = (parseInt(s.pending, 10) > 0 || parseInt(s.processing, 10) > 0);
					var changed = _prevStats && (
						_prevStats.pending !== s.pending ||
						_prevStats.processing !== s.processing ||
						_prevStats.completed !== s.completed ||
						_prevStats.failed !== s.failed
					);
					_prevStats = s;

					if (changed) {
						schedulePageReload();
					}

					if (nowActive && !_isActive) {
						_isActive = true;
						startFastPoll();
					} else if (!nowActive && _isActive) {
						_isActive = false;
						startSlowPoll();
					}
				}
			} catch (e) {}
		};
		xhr.send('action=lumo_get_queue_stats&nonce=' + encodeURIComponent(nonce));
	}

	function schedulePageReload() {
		if (_reloadTimer) {
			clearTimeout(_reloadTimer);
		}
		_reloadTimer = setTimeout(function() {
			window.location.reload();
		}, 8000);
	}

	function startFastPoll() {
		if (_pollTimer) {
			clearInterval(_pollTimer);
		}
		_pollTimer = setInterval(pollStats, 10000);
	}

	function startSlowPoll() {
		if (_pollTimer) {
			clearInterval(_pollTimer);
		}
		_pollTimer = setInterval(pollStats, 30000);
	}

	function onReady(fn) {
		if (document.readyState === 'loading') {
			document.addEventListener('DOMContentLoaded', fn);
		} else {
			fn();
		}
	}

	onReady(function() {
		var pendingEl = document.getElementById('lumo-stat-pending');
		var processingEl = document.getElementById('lumo-stat-processing');
		var initPending = parseInt((pendingEl && pendingEl.textContent) ? pendingEl.textContent : '0', 10);
		var initProcessing = parseInt((processingEl && processingEl.textContent) ? processingEl.textContent : '0', 10);
		_isActive = (initPending > 0 || initProcessing > 0);
		if (_isActive) {
			startFastPoll();
		} else {
			startSlowPoll();
		}

		var stopBtn = document.getElementById('lumo-stop-reset-all');
		if (stopBtn) {
			stopBtn.addEventListener('click', function(e) {
				e.preventDefault();
				doAction(this, 'lumo_reset_everything', strings.confirm_stop_reset_all || '', 120000);
			});
		}

		var clearCompletedBtn = document.getElementById('lumo-clear-completed');
		if (clearCompletedBtn) {
			clearCompletedBtn.addEventListener('click', function(e) {
				e.preventDefault();
				doAction(this, 'lumo_clear_completed_jobs', strings.confirm_clear_completed || '');
			});
		}

		var cancelWpmlBtn = document.getElementById('lumo-cancel-wpml-jobs');
		if (cancelWpmlBtn) {
			cancelWpmlBtn.addEventListener('click', function(e) {
				e.preventDefault();
				doAction(this, 'lumo_cancel_wpml_jobs', strings.confirm_cancel_wpml || '');
			});
		}

		var pilotHeader = document.getElementById('lumo-pilot-controls-toggle');
		if (pilotHeader && typeof jQuery !== 'undefined') {
			jQuery(pilotHeader).on('click', function() {
				jQuery('#lumo-pilot-controls').slideToggle();
				jQuery(this).find('.dashicons-arrow-down-alt2, .dashicons-arrow-up-alt2').toggleClass('dashicons-arrow-down-alt2 dashicons-arrow-up-alt2');
			});
		}
	});
})();

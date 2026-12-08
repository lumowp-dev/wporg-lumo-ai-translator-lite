(function() {
	function onReady(fn) {
		if (document.readyState === 'loading') {
			document.addEventListener('DOMContentLoaded', fn);
		} else {
			fn();
		}
	}

	onReady(function() {
		var tabs = document.querySelectorAll('.lumo-inner-tab');
		tabs.forEach(function(tab) {
			tab.addEventListener('click', function() {
				tabs.forEach(function(t) {
					t.classList.remove('active');
				});
				document.querySelectorAll('.lumo-inner-tab-content').forEach(function(c) {
					c.classList.remove('active');
				});
				this.classList.add('active');
				var panel = document.getElementById('tab-' + this.getAttribute('data-tab'));
				if (panel) {
					panel.classList.add('active');
				}
			});
		});

		var testBtn = document.getElementById('test-cron-btn');
		if (testBtn) {
			testBtn.addEventListener('click', lumoTestCron);
		}
	});

	function lumoTestCron() {
		var btn = document.getElementById('test-cron-btn');
		var resultDiv = document.getElementById('cron-test-result');
		if (!btn || !resultDiv || typeof lumoCronSetup === 'undefined' || !lumoCronSetup.cronUrl) {
			return;
		}

		var originalHtml = btn.innerHTML;
		var okLabel = (lumoCronSetup.strings && lumoCronSetup.strings.ok) ? lumoCronSetup.strings.ok : 'OK!';
		var errLabel = (lumoCronSetup.strings && lumoCronSetup.strings.error) ? lumoCronSetup.strings.error : 'Error';

		btn.disabled = true;
		btn.innerHTML = '<span class="dashicons dashicons-update lumo-spinning"></span>';
		resultDiv.innerHTML = '';

		fetch(lumoCronSetup.cronUrl)
			.then(function(response) {
				return response.json();
			})
			.then(function(data) {
				var status = data && data.status ? data.status : '';
				resultDiv.innerHTML = '<div class="lumo-alert lumo-alert-success"><strong><span class="dashicons dashicons-yes-alt"></span> ' + okLabel + '</strong> ' + status + '</div>';
				btn.disabled = false;
				btn.innerHTML = originalHtml;
			})
			.catch(function() {
				resultDiv.innerHTML = '<div class="lumo-alert lumo-alert-danger"><strong><span class="dashicons dashicons-warning"></span> ' + errLabel + '</strong></div>';
				btn.disabled = false;
				btn.innerHTML = originalHtml;
			});
	}
})();

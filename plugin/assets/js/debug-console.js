(function() {
	if (typeof lumoDebugConsole === 'undefined') {
		return;
	}

	var ajaxUrl = lumoDebugConsole.ajaxUrl;
	var nonce = lumoDebugConsole.nonce;

	window.lumoDebug = function(postId, targetLang) {
		targetLang = targetLang || 'fr';
		console.log('%c[Lumo] Fetching debug for post #' + postId + ' → ' + targetLang + ' ...', 'color:#2196F3');
		return fetch(ajaxUrl, {
			method: 'POST',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: 'action=lumo_debug_translation&post_id=' + postId + '&target_lang=' + targetLang + '&nonce=' + nonce
		})
			.then(function(r) {
				return r.json();
			})
			.then(function(d) {
				if (!d.success) {
					console.error('[Lumo] Debug failed:', d.data);
					return d;
				}
				var r = d.data;
				console.log('%c═══ Lumo Translation Debug ═══', 'color:#4CAF50;font-size:14px;font-weight:bold');
				console.log('%cOriginal Post', 'font-weight:bold', r.original_post);
				if (r.wpml) {
					console.log('%cWPML Chain', 'font-weight:bold', 'trid=' + r.wpml.trid, r.wpml.target_translation);
					if (r.wpml.translation_status) {
						console.log('%cStatus', 'font-weight:bold', r.wpml.translation_status);
					}
					if (r.wpml.jobs && r.wpml.jobs.length) {
						console.log('%cJobs', 'font-weight:bold', r.wpml.jobs);
					}
					if (r.wpml.fields && r.wpml.fields.length) {
						console.log('%cicl_translate fields (' + r.wpml.fields.length + '):', 'font-weight:bold');
						console.table(r.wpml.fields.map(function(f) {
							var row = {
								tid: f.tid,
								type: f.field_type,
								finished: f.finished ? 'YES' : 'NO',
								orig: f.orig_preview,
								trans: f.trans_preview
							};
							if (f._pkg) {
								row.pkg_synced = f._pkg.has_translation ? 'YES' : 'NO';
								row.pkg_value = f._pkg.trans_value || '';
							}
							return row;
						}));
						var unfinished = r.wpml.fields.filter(function(f) {
							return !f.finished;
						});
						if (unfinished.length) {
							console.warn('%c' + unfinished.length + ' UNFINISHED fields:', 'color:red;font-weight:bold', unfinished.map(function(f) {
								return f.field_type;
							}).join(', '));
						}
						var pkgFields = r.wpml.fields.filter(function(f) {
							return f._pkg;
						});
						var unsyncedPkg = pkgFields.filter(function(f) {
							return !f._pkg.has_translation;
						});
						if (unsyncedPkg.length) {
							console.warn('%c' + unsyncedPkg.length + ' package strings NOT in icl_string_translations:', 'color:orange;font-weight:bold', unsyncedPkg.map(function(f) {
								return f.field_type;
							}).join(', '));
						}
					}
				}
				if (r.wpml_api_test && r.wpml_api_test.sample_string_id) {
					var t = r.wpml_api_test;
					var color = t.is_translated ? 'color:green;font-weight:bold' : 'color:red;font-weight:bold';
					console.log('%cWPML API Live Test (string #' + t.sample_string_id + '):', color, t.is_translated ? 'TRANSLATED' : 'STILL ENGLISH', {
						original: t.original,
						wpml_returns: t.wpml_returns,
						db_has_translation: t.db_has_translation,
						db_value: t.db_value,
						context: t.context,
						name: t.name
					});
				}
				if (r.translated_post) {
					console.log('%cTranslated Post', 'font-weight:bold', r.translated_post);
					if (r.translated_post.content_vs_original) {
						var mc = r.translated_post.content_vs_original === 'IDENTICAL' ? 'color:green;font-weight:bold' : 'color:orange;font-weight:bold';
						console.log('%cContent vs Original: ' + r.translated_post.content_vs_original, mc, '(orig=' + r.translated_post.original_content_length + ' trans=' + r.translated_post.content_length + ')');
					}
				}
				if (r.lumo_queue) {
					console.log('%cLumo Queue', 'font-weight:bold', r.lumo_queue);
				}
				console.log('%c═══════════════════════════════', 'color:#4CAF50');
				return d;
			});
	};

	window.lumoFlush = function(postId) {
		postId = postId || 0;
		console.log('%c[Lumo] Flushing ALL WPML caches...', 'color:#FF9800;font-weight:bold');
		return fetch(ajaxUrl, {
			method: 'POST',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: 'action=lumo_flush_wpml_caches&post_id=' + postId + '&nonce=' + nonce
		})
			.then(function(r) {
				return r.json();
			})
			.then(function(d) {
				if (d.success) {
					console.log('%c[Lumo] Caches flushed!', 'color:#4CAF50;font-weight:bold', d.data.cleared);
					console.log('%c Reload the page to see fresh content.', 'color:#2196F3');
				} else {
					console.error('[Lumo] Flush failed:', d.data);
				}
				return d;
			});
	};

	window.lumoCompile = function(postId, targetLang) {
		targetLang = targetLang || 'fr';
		console.log('%c[Lumo] Recompiling content for post #' + postId + ' → ' + targetLang + ' ...', 'color:#9C27B0;font-weight:bold');
		return fetch(ajaxUrl, {
			method: 'POST',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: 'action=lumo_recompile_content&post_id=' + postId + '&target_lang=' + targetLang + '&nonce=' + nonce
		})
			.then(function(r) {
				return r.json();
			})
			.then(function(d) {
				if (d.success) {
					console.log('%c[Lumo] Content recompiled!', 'color:#4CAF50;font-weight:bold', d.data);
					console.log('%c Reload the page to see the translated content.', 'color:#2196F3');
				} else {
					console.error('[Lumo] Recompile failed:', d.data);
				}
				return d;
			});
	};
})();

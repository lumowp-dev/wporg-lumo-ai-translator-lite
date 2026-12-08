(function() {
	var shape = 'M5 1h10a4 4 0 0 1 4 4v10a4 4 0 0 1-4 4H5a4 4 0 0 1-4-4V5a4 4 0 0 1 4-4Zm0 2A2 2 0 0 0 3 5v10a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V5a2 2 0 0 0-2-2Z';
	var letter = 'M7 5v10h6.5v-2.2H9.2V5Z';

	function makeSvg(c) {
		return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="' + c + '" d="' + shape + '"/><path fill="' + c + '" d="' + letter + '"/></svg>';
	}

	function makeUrl(c) {
		return 'url("data:image/svg+xml;base64,' + btoa(makeSvg(c)) + '")';
	}

	var purple = makeUrl('#8b5cf6');
	var white = makeUrl('#ffffff');

	function apply() {
		var li = document.getElementById('toplevel_page_lumo-wp');
		if (!li) {
			return;
		}
		var img = li.querySelector('.wp-menu-image');
		if (!img) {
			return;
		}
		var isActive = li.classList.contains('current') || li.classList.contains('wp-has-current-submenu');
		img.style.setProperty('background-image', isActive ? white : purple, 'important');
	}

	apply();

	var menu = document.getElementById('adminmenu');
	if (!menu) {
		return;
	}

	new MutationObserver(function() {
		apply();
	}).observe(menu, { attributes: true, subtree: true, attributeFilter: ['class'] });

	menu.addEventListener('mouseenter', function(e) {
		var li = e.target.closest('#toplevel_page_lumo-wp');
		if (li) {
			var img = li.querySelector('.wp-menu-image');
			if (img) {
				img.style.setProperty('background-image', white, 'important');
			}
		}
	}, true);

	menu.addEventListener('mouseleave', function(e) {
		var li = e.target.closest('#toplevel_page_lumo-wp');
		if (li) {
			apply();
		}
	}, true);
})();

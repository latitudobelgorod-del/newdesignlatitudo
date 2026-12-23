// Контакты региона: переключатель карт офиса и склада.
(function () {
	'use strict';

	function initMaps(root) {
		var btns = root.querySelectorAll('[data-nd-map-btn]');
		var maps = root.querySelectorAll('[data-nd-map]');
		if (btns.length < 2) return;

		for (var i = 0; i < btns.length; i++) {
			btns[i].addEventListener('click', function () {
				var idx = this.getAttribute('data-nd-map-btn');
				for (var j = 0; j < maps.length; j++) {
					maps[j].classList.toggle('is-active', maps[j].getAttribute('data-nd-map') === idx);
				}
				for (var k = 0; k < btns.length; k++) {
					var active = btns[k] === this;
					btns[k].classList.toggle('is-active', active);
					btns[k].setAttribute('aria-pressed', active ? 'true' : 'false');
				}
			});
		}
	}

	function initAll() {
		var maps = document.querySelectorAll('[data-nd-maps]');
		for (var j = 0; j < maps.length; j++) initMaps(maps[j]);
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', initAll);
	} else {
		initAll();
	}
})();

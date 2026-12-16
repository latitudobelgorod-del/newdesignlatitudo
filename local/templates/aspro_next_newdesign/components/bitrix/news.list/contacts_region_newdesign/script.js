// Контакты региона: листалка галереи, переключатель карт и вкладки менеджеров.
(function () {
	'use strict';

	function initGallery(root) {
		var track = root.querySelector('[data-nd-gallery-track]');
		var prev = root.querySelector('[data-nd-gallery-prev]');
		var next = root.querySelector('[data-nd-gallery-next]');
		if (!track) return;

		function render() {
			var scrollable = track.scrollWidth - track.clientWidth > 1;
			if (prev) prev.disabled = !scrollable || track.scrollLeft <= 1;
			if (next) next.disabled = !scrollable || track.scrollLeft + track.clientWidth >= track.scrollWidth - 1;
		}

		if (prev) prev.addEventListener('click', function () { track.scrollLeft -= track.clientWidth; });
		if (next) next.addEventListener('click', function () { track.scrollLeft += track.clientWidth; });
		track.addEventListener('scroll', render, { passive: true });
		window.addEventListener('resize', render);
		render();
	}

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

	function initStaff(root) {
		var tabs = [];
		var panels = [];
		var i;

		for (i = 0; i < root.querySelectorAll('[data-nd-staff-tab]').length; i++) {
			tabs.push(root.querySelectorAll('[data-nd-staff-tab]')[i]);
		}
		for (i = 0; i < root.querySelectorAll('[data-nd-staff-panel]').length; i++) {
			panels.push(root.querySelectorAll('[data-nd-staff-panel]')[i]);
		}
		if (!tabs.length || !panels.length) return;

		function activate(value, focusTab) {
			for (var a = 0; a < tabs.length; a++) {
				var isActive = tabs[a].getAttribute('data-nd-staff-tab') === value;
				tabs[a].setAttribute('aria-selected', isActive ? 'true' : 'false');
				tabs[a].tabIndex = isActive ? 0 : -1;
				if (isActive && focusTab) {
					tabs[a].focus();
					var list = tabs[a].parentNode;
					if (list && list.scrollWidth > list.clientWidth) {
						tabs[a].scrollIntoView({ block: 'nearest', inline: 'nearest' });
					}
				}
			}
			for (var p = 0; p < panels.length; p++) {
				var activePanel = panels[p].getAttribute('data-nd-staff-panel') === value;
				panels[p].hidden = activePanel ? false : 'until-found';
			}
		}

		for (var t = 0; t < tabs.length; t++) {
			(function (tab, index) {
				tab.addEventListener('click', function () {
					activate(tab.getAttribute('data-nd-staff-tab'), false);
				});
				tab.addEventListener('keydown', function (event) {
					var next = null;
					if (event.key === 'ArrowRight') {
						next = tabs[(index + 1) % tabs.length];
					} else if (event.key === 'ArrowLeft') {
						next = tabs[(index - 1 + tabs.length) % tabs.length];
					} else if (event.key === 'Home') {
						next = tabs[0];
					} else if (event.key === 'End') {
						next = tabs[tabs.length - 1];
					}
					if (!next) return;
					event.preventDefault();
					activate(next.getAttribute('data-nd-staff-tab'), true);
				});
			})(tabs[t], t);
		}

		for (var p = 0; p < panels.length; p++) {
			(function (panel) {
				panel.addEventListener('beforematch', function () {
					activate(panel.getAttribute('data-nd-staff-panel'), false);
				});
			})(panels[p]);
		}
	}

	function initAll() {
		var galleries = document.querySelectorAll('[data-nd-gallery]');
		for (var i = 0; i < galleries.length; i++) initGallery(galleries[i]);
		var maps = document.querySelectorAll('[data-nd-maps]');
		for (var j = 0; j < maps.length; j++) initMaps(maps[j]);
		var staffs = document.querySelectorAll('[data-nd-staff]');
		for (var k = 0; k < staffs.length; k++) initStaff(staffs[k]);
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', initAll);
	} else {
		initAll();
	}
})();

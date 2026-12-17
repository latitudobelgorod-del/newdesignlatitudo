// Контакты региона: лента галереи с переключателем на сетку и карты.
(function () {
	'use strict';

	function initGallery(root) {
		var track = root.querySelector('[data-nd-gallery-track]');
		var prev = root.querySelector('[data-nd-gallery-prev]');
		var next = root.querySelector('[data-nd-gallery-next]');
		var currentNum = root.querySelector('[data-nd-gallery-current]');
		var sliderView = root.querySelector('[data-nd-gallery-slider]');
		var gridView = root.querySelector('[data-nd-gallery-grid]');
		var viewBtns = root.querySelectorAll('[data-nd-gallery-view]');

		function updateCounter() {
			if (!track || !currentNum) return;
			var items = track.querySelectorAll('.nd-region__shot');
			if (!items.length) return;
			var styles = window.getComputedStyle(track);
			var gap = parseFloat(styles.columnGap || styles.gap) || 0;
			var step = items[0].getBoundingClientRect().width + gap;
			var idx = step > 0 ? Math.round(track.scrollLeft / step) : 0;
			idx = Math.max(0, Math.min(items.length - 1, idx));
			currentNum.textContent = idx + 1;
		}

		function render() {
			if (!track) return;
			var scrollable = track.scrollWidth - track.clientWidth > 1;
			if (prev) prev.disabled = !scrollable || track.scrollLeft <= 1;
			if (next) next.disabled = !scrollable || track.scrollLeft + track.clientWidth >= track.scrollWidth - 1;
			updateCounter();
		}

		if (track) {
			if (prev) prev.addEventListener('click', function () { track.scrollLeft -= track.clientWidth; });
			if (next) next.addEventListener('click', function () { track.scrollLeft += track.clientWidth; });
			track.addEventListener('scroll', render, { passive: true });
		}
		window.addEventListener('resize', render);

		for (var b = 0; b < viewBtns.length; b++) {
			viewBtns[b].addEventListener('click', function () {
				var mode = this.getAttribute('data-nd-gallery-view');
				var isSlider = mode === 'slider';
				if (sliderView) sliderView.hidden = !isSlider;
				if (gridView) gridView.hidden = isSlider;
				for (var k = 0; k < viewBtns.length; k++) {
					var on = viewBtns[k] === this;
					viewBtns[k].classList.toggle('is-active', on);
					viewBtns[k].setAttribute('aria-pressed', on ? 'true' : 'false');
				}
				if (isSlider) render();
			});
		}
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

	function initAll() {
		var galleries = document.querySelectorAll('[data-nd-gallery]');
		for (var i = 0; i < galleries.length; i++) initGallery(galleries[i]);
		var maps = document.querySelectorAll('[data-nd-maps]');
		for (var j = 0; j < maps.length; j++) initMaps(maps[j]);
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', initAll);
	} else {
		initAll();
	}
})();

// Контакты региона: галерея (слайдер и сетка) и переключатель карт.
(function () {
	'use strict';

	function initGallery(root) {
		var slides = root.querySelectorAll('[data-nd-gallery-slide]');
		var dots = root.querySelectorAll('[data-nd-gallery-dot]');
		var total = slides.length;
		if (!total) return;

		var current = 0;
		var VISIBLE = 5;
		var currentNum = root.querySelector('[data-nd-gallery-current]');
		var prev = root.querySelector('[data-nd-gallery-prev]');
		var next = root.querySelector('[data-nd-gallery-next]');
		var sliderView = root.querySelector('[data-nd-gallery-slider]');
		var gridView = root.querySelector('[data-nd-gallery-grid]');
		var viewBtns = root.querySelectorAll('[data-nd-gallery-view]');

		function updateDots() {
			if (total <= VISIBLE) return;
			var half = Math.floor(VISIBLE / 2);
			var start = current - half;
			if (start < 0) start = 0;
			if (start + VISIBLE > total) start = total - VISIBLE;
			for (var i = 0; i < dots.length; i++) {
				dots[i].classList.remove('is-hidden', 'is-small');
				var pos = i - start;
				if (pos < 0 || pos >= VISIBLE) {
					dots[i].classList.add('is-hidden');
				} else if (pos === 0 || pos === VISIBLE - 1) {
					dots[i].classList.add('is-small');
				}
			}
		}

		function goTo(n) {
			slides[current].classList.remove('is-active');
			if (dots[current]) dots[current].classList.remove('is-active');
			current = (n % total + total) % total;
			slides[current].classList.add('is-active');
			if (dots[current]) dots[current].classList.add('is-active');
			if (currentNum) currentNum.textContent = current + 1;
			updateDots();
		}

		if (prev) prev.addEventListener('click', function () { goTo(current - 1); });
		if (next) next.addEventListener('click', function () { goTo(current + 1); });
		for (var d = 0; d < dots.length; d++) {
			dots[d].addEventListener('click', function () {
				goTo(parseInt(this.getAttribute('data-nd-gallery-dot'), 10));
			});
		}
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
			});
		}
		updateDots();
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

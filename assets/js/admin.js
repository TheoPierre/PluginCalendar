/* PluginCalendar — administration : réglages en onglets, aperçu en direct, assistant, couleurs. */
(function ($) {
	'use strict';

	$(function () {
		var $form = $('#pcal-settings-form');

		/* ---------- Couleurs ---------- */
		if ($.fn.wpColorPicker) {
			$('.pcal-color-field').wpColorPicker({
				change: function (event, ui) {
					var $input = $(event.target);
					setTimeout(function () { $input.val(ui.color.toString()).trigger('pcal:change'); }, 0);
				},
				clear: function (event) { $(event.target).closest('.wp-picker-container').find('.pcal-color-field').val('').trigger('pcal:change'); }
			});
			$(document).ajaxComplete(function (event, xhr, settings) {
				if (settings && typeof settings.data === 'string' && settings.data.indexOf('action=add-tag') !== -1) {
					$('#pcal_text_color').val('').trigger('change');
				}
			});
		}

		/* ---------- Page Importer : zone de dépôt du fichier ---------- */
		$('.pcal-drop').each(function () {
			var $drop = $(this), $input = $drop.find('input[type=file]'), $name = $drop.find('.pcal-drop-name');
			$input.on('change', function () {
				var f = this.files && this.files[0];
				$name.text(f ? f.name : $name.data('empty'));
				$drop.toggleClass('has-file', !!f);
			});
			$drop.on('dragenter dragover', function () { $drop.addClass('is-over'); })
				.on('dragleave drop', function () { $drop.removeClass('is-over'); });
		});

		/* ---------- Onglets ---------- */
		var $tabs = $('.pcal-tabs [role=tab]');
		function showTab(id, focus) {
			if (!$tabs.filter('[data-tab="' + id + '"]').length) { id = $tabs.first().data('tab'); }
			$tabs.each(function () {
				var on = $(this).data('tab') === id;
				$(this).attr({ 'aria-selected': on ? 'true' : 'false', tabindex: on ? '0' : '-1' });
				$('#pcal-panel-' + $(this).data('tab')).prop('hidden', !on);
				if (on && focus) { this.focus(); }
			});
			$('.pcal-settings').attr('data-tab', id);
			if (history.replaceState) { history.replaceState(null, '', '#' + id); }
			$form.find('input[name=_wp_http_referer]').val(function (i, v) { return String(v).split('#')[0] + '#' + id; });
		}
		if ($tabs.length) {
			$tabs.on('click', function () { showTab($(this).data('tab')); });
			$tabs.on('keydown', function (e) {
				var i = $tabs.index(this);
				if (e.key === 'ArrowRight' || e.key === 'ArrowLeft') {
					e.preventDefault();
					var n = (i + (e.key === 'ArrowRight' ? 1 : -1) + $tabs.length) % $tabs.length;
					showTab($tabs.eq(n).data('tab'), true);
				}
			});
			showTab((location.hash || '').replace('#', ''));
		}

		/* ---------- Modifications non enregistrées ---------- */
		var dirty = false;
		$form.on('change input pcal:change', ':input', function () {
			if (!dirty) { dirty = true; $('.pcal-dirty').prop('hidden', false); }
			preview();
		});
		$form.on('submit', function () { dirty = false; });
		window.addEventListener('beforeunload', function (e) { if (dirty) { e.preventDefault(); e.returnValue = ''; } });

		/* ---------- Aperçu en direct ---------- */
		var $pv = $('#pcal-preview');
		function val(key) {
			var $el = $form.find('[data-preview="' + key + '"]');
			if ($el.is(':radio')) { return $el.filter(':checked'); }
			if ($el.is(':checkbox')) { return $el.is(':checked'); }
			return $el.val();
		}
		function preview() {
			if (!$pv.length) { return; }
			var accent = val('accent_color') || '#4caf50';
			var $size = val('text_size');
			var scale = parseFloat(($size && $size.data('scale')) || 1);
			var cell = parseInt(val('cell_height'), 10) || 130;
			var nocat = val('default_color') || '#dde1e4';
			var nocatText = val('default_text_color') || '';
			$('.pcal-settings, .pcal-wizard').css('--pcal-admin-accent', accent);
			$pv.css({ '--pcal-pv-scale': scale, '--pcal-pv-cell': Math.max(34, Math.round(cell / 3)) + 'px' });
			$pv.find('.pcal-pv-nocat').css({ background: nocat, color: nocatText || '' });
			$pv.toggleClass('no-weekends', !val('show_weekends'));
			$pv.find('.pcal-pv-legend').prop('hidden', !val('show_legend'));
		}
		preview();

		/* ---------- Copier le shortcode ---------- */
		$('.pcal-copy').on('click', function () {
			var $btn = $(this);
			var text = $($btn.data('copy')).text();
			var done = function () { var old = $btn.text(); $btn.text('Copié ✓'); setTimeout(function () { $btn.text(old); }, 1500); };
			if (navigator.clipboard) { navigator.clipboard.writeText(text).then(done); } else { done(); }
		});

		/* ---------- Assistant : choix de la source ---------- */
		$('.pcal-wiz-choices [data-choice]').on('click', function () {
			var c = $(this).data('choice');
			$('.pcal-wiz-choices [data-choice]').attr('aria-selected', 'false');
			$(this).attr('aria-selected', 'true');
			$('[data-choice-panel]').each(function () { $(this).prop('hidden', $(this).data('choice-panel') !== c); });
		});

		/* ---------- Écran d'un événement ---------- */
		var $allDay = $('#pcal_all_day');
		var toggle = function () { $('.pcal-event-fields .pcal-time').toggle(!$allDay.is(':checked')); };
		$allDay.on('change', toggle);
		toggle();
		$('#pcal_start_date').on('change', function () {
			var $end = $('#pcal_end_date');
			if (!$end.val() || $end.val() < this.value) { $end.val(this.value); }
		});
	});
})(jQuery);

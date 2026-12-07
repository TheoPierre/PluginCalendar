/* Calendrier Maison — administration : sélecteurs de couleur et champs « Toute la journée ». */
(function ($) {
	'use strict';
	$(function () {
		if ($.fn.wpColorPicker) {
			$('.pcal-color-field').wpColorPicker();
			// Réinitialise les sélecteurs après l'ajout AJAX d'une catégorie.
			$(document).ajaxComplete(function (event, xhr, settings) {
				if (settings && typeof settings.data === 'string' && settings.data.indexOf('action=add-tag') !== -1) {
					$('#pcal_text_color').val('').trigger('change');
				}
			});
		}
		var $allDay = $('#pcal_all_day');
		var toggle = function () { $('.pcal-event-fields .pcal-time').toggle(!$allDay.is(':checked')); };
		$allDay.on('change', toggle);
		toggle();
		// Fin automatiquement après le début.
		$('#pcal_start_date').on('change', function () {
			var $end = $('#pcal_end_date');
			if (!$end.val() || $end.val() < this.value) { $end.val(this.value); }
		});
	});
})(jQuery);

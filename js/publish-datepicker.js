var TAOScheduleUpdate = TAOScheduleUpdate || {};

jQuery(document).ready(function ($) {
	const options = {
		dayNamesMin: TAOScheduleUpdate.datepicker.daynames, // Infused by wp_localize script
		monthNames: TAOScheduleUpdate.datepicker.monthnames, // Infused by wp_localize script
		dateFormat: TAOScheduleUpdate.datepicker.dateformat, // Infused by wp_localize script
		minDate: $.datepicker.parseDate(
			'dd.mm.yy',
			TAOScheduleUpdate.datepicker.today
		),
		showOtherMonths: true,
		firstDay: 1,
		altField: '#' + TAOScheduleUpdate.datepicker.elementid,
		altFormat: 'dd.mm.yy',
	};

	const display = $('#' + TAOScheduleUpdate.datepicker.displayid);
	display
		.prop('readOnly', true)
		.datepicker(options)
		.on('change', TAOScheduleUpdate.checkTime);
	$('#tao-clear-date').on('click', function () {
		display.datepicker('setDate', null);
		$('#' + TAOScheduleUpdate.datepicker.elementid)
			.val('')
			.trigger('change');
	});

	$('#publish').val(TAOScheduleUpdate.text.save);

	$('#' + TAOScheduleUpdate.datepicker.elementid).on(
		'change',
		function (evt) {
			TAOScheduleUpdate.checkTime();
		}
	);

	$('#tao_sc_publish_pubdate_time').on('change', function (evt) {
		TAOScheduleUpdate.checkTime();
	});

	$('select[name=tao_sc_publish_pubdate_time_mins]').on(
		'change',
		function (evt) {
			TAOScheduleUpdate.checkTime();
		}
	);
});

TAOScheduleUpdate.checkTime = function () {
	const $ = jQuery;
	let dt, datestring, currentGmt;

	const pattern = /(\d{2})\.(\d{2})\.(\d{4}) (\d{2})\:(\d{2})/;
	const now = new Date();
	let st = $('#' + TAOScheduleUpdate.datepicker.elementid).val();
	const time =
		$('#tao_sc_publish_pubdate_time').find(':selected').val() +
		':' +
		$('select[name=tao_sc_publish_pubdate_time_mins]')
			.find(':selected')
			.val();
	st += ' ' + time;

	currentGmt = $('#tao_used_gmt').val();
	datestring = st.replace(pattern, '$3-$2-$1T$4:$5:00');
	dt = new Date(datestring + currentGmt);

	if (now.getTime() > dt.getTime()) {
		$('#pastmsg').show();
	} else {
		$('#pastmsg').hide();
	}
};

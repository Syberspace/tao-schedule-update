window.TAOScheduleUpdate = window.TAOScheduleUpdate || {};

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

	// Gutenberg hard-codes its status choices. Only label the current copy,
	// without adding a selectable status to regular posts.
	const editor = document.querySelector('#editor.block-editor__container');
	if (editor) {
		const labelStatus = () => {
			const sidebar = editor.querySelector('.editor-sidebar');
			if (!sidebar) {
				return;
			}
			const status = window.wp.data
				.select('core/editor')
				.getEditedPostAttribute('status');
			const label = TAOScheduleUpdate.text.status;
			if (status !== 'tao_sc_publish' || status === label) {
				return;
			}

			// Earlier versions leave custom statuses blank.
			const legacy = sidebar.querySelector(
				'.editor-post-status__toggle, .editor-post-status.is-read-only'
			);
			if (legacy && !legacy.textContent.trim()) {
				legacy.textContent = label;
				legacy.setAttribute('aria-label', label);
			}

			// DataForms falls back to the stored identifier.
			const values = sidebar.querySelectorAll(
				'.dataforms-layouts-panel__field-control span'
			);
			for (const value of values) {
				if (!value.childElementCount && value.textContent === status) {
					value.firstChild.nodeValue = label;
				}
			}
		};
		// The sidebar can be closed and mounted again during editing.
		new MutationObserver(labelStatus).observe(editor, {
			childList: true,
			subtree: true,
		});
		labelStatus();
	}

	$('#' + TAOScheduleUpdate.datepicker.elementid).on('change', function () {
		TAOScheduleUpdate.checkTime();
	});

	$('#tao_sc_publish_pubdate_time').on('change', function () {
		TAOScheduleUpdate.checkTime();
	});

	$('select[name=tao_sc_publish_pubdate_time_mins]').on(
		'change',
		function () {
			TAOScheduleUpdate.checkTime();
		}
	);
});

TAOScheduleUpdate.checkTime = function () {
	const $ = jQuery;

	const pattern = /(\d{2})\.(\d{2})\.(\d{4}) (\d{2}):(\d{2})/;
	const now = new Date();
	let st = $('#' + TAOScheduleUpdate.datepicker.elementid).val();
	const time =
		$('#tao_sc_publish_pubdate_time').find(':selected').val() +
		':' +
		$('select[name=tao_sc_publish_pubdate_time_mins]')
			.find(':selected')
			.val();
	st += ' ' + time;

	const currentGmt = $('#tao_used_gmt').val();
	const datestring = st.replace(pattern, '$3-$2-$1T$4:$5:00');
	const dt = new Date(datestring + currentGmt);

	if (now.getTime() > dt.getTime()) {
		$('#pastmsg').show();
	} else {
		$('#pastmsg').hide();
	}
};

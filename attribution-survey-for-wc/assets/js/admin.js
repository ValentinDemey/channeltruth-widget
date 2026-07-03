/**
 * ChannelTruth — wp-admin screen behaviour.
 *
 * Two independent, feature-detected pieces live in this file so it can
 * be enqueued once for the whole admin page:
 *  - the Settings tab's repeatable "options" list (add/remove/reorder)
 *  - the Dashboard tab's stats cards, table and Chart.js graphs, fetched
 *    from the aswc/v1/stats/* REST proxy.
 *
 * Depends on the `aswcAdmin` object localized by includes/class-admin.php
 * and, for the dashboard, the locally vendored Chart.js (assets/vendor).
 */
( function () {
	'use strict';

	document.addEventListener( 'DOMContentLoaded', function () {
		try {
			initOptionsRepeater();
		} catch ( repeaterError ) {
			// Settings form still submits fine without the repeater JS.
		}

		try {
			initSettingsPreview();
		} catch ( previewError ) {
			// Non-fatal; the form still saves fine without a live preview.
		}

		try {
			initDeleteConfirm();
		} catch ( confirmError ) {
			// Non-fatal; link still works, just without a confirm prompt.
		}

		try {
			initDashboard();
		} catch ( dashboardError ) {
			// Non-fatal; cards/table simply stay in their loading state.
		}
	} );

	/**
	 * Wires up the "Options" repeater on the Settings tab.
	 */
	function initOptionsRepeater() {
		var repeater = document.getElementById( 'aswc-options-repeater' );
		var addButton = document.getElementById( 'aswc-add-option' );

		if ( ! repeater || ! addButton ) {
			return;
		}

		var counter = 0;

		addButton.addEventListener( 'click', function () {
			counter += 1;
			repeater.appendChild( buildOptionRow( 'new-' + Date.now() + '-' + counter, '', '' ) );
			var newInput = repeater.lastElementChild.querySelector( 'input[type="text"]' );
			if ( newInput ) {
				newInput.focus();
			}
		} );

		repeater.addEventListener( 'click', function ( event ) {
			var target = event.target;
			if ( ! ( target instanceof Element ) ) {
				return;
			}
			var row = target.closest( '.aswc-option-row' );
			if ( ! row ) {
				return;
			}

			if ( target.classList.contains( 'aswc-remove-option' ) ) {
				row.remove();
			} else if ( target.classList.contains( 'aswc-move-up' ) ) {
				var prev = row.previousElementSibling;
				if ( prev ) {
					row.parentNode.insertBefore( row, prev );
				}
			} else if ( target.classList.contains( 'aswc-move-down' ) ) {
				var next = row.nextElementSibling;
				if ( next ) {
					row.parentNode.insertBefore( next, row );
				}
			}
		} );
	}

	/**
	 * Builds one repeater row via DOM APIs (no innerHTML with dynamic values).
	 *
	 * @param {string} key   Unique row key used in the field names.
	 * @param {string} label Initial label value.
	 * @param {string} slug  Initial slug value.
	 * @return {HTMLElement}
	 */
	function buildOptionRow( key, label, slug ) {
		var row = document.createElement( 'div' );
		row.className = 'aswc-option-row';
		row.setAttribute( 'data-row-key', key );

		var labelInput = document.createElement( 'input' );
		labelInput.type = 'text';
		labelInput.className = 'regular-text';
		labelInput.name = 'aswc_options[' + key + '][label]';
		labelInput.value = label;
		row.appendChild( labelInput );

		var slugInput = document.createElement( 'input' );
		slugInput.type = 'hidden';
		slugInput.name = 'aswc_options[' + key + '][slug]';
		slugInput.value = slug;
		row.appendChild( slugInput );

		row.appendChild( buildRowButton( 'aswc-move-up', String.fromCharCode( 8593 ) ) );
		row.appendChild( buildRowButton( 'aswc-move-down', String.fromCharCode( 8595 ) ) );
		row.appendChild( buildRowButton( 'aswc-remove-option', String.fromCharCode( 215 ) ) );

		return row;
	}

	/**
	 * @param {string} className Button class.
	 * @param {string} label     Button text.
	 * @return {HTMLButtonElement}
	 */
	function buildRowButton( className, label ) {
		var button = document.createElement( 'button' );
		button.type = 'button';
		button.className = 'button ' + className;
		button.textContent = label;
		return button;
	}

	/**
	 * Wires up the live "as customers will see it" preview on the
	 * Settings tab. Reads straight from the form fields (including
	 * unsaved edits) and re-renders on every relevant change — it never
	 * touches the network, so option buttons here don't submit anything.
	 */
	function initSettingsPreview() {
		var preview = document.getElementById( 'aswc-settings-preview' );
		var questionField = document.getElementById( 'aswc_question' );
		var repeater = document.getElementById( 'aswc-options-repeater' );
		var enabledField = document.getElementById( 'aswc_enabled' );
		var otherField = document.getElementById( 'aswc_other_enabled' );

		if ( ! preview || ! questionField || ! repeater ) {
			return;
		}

		var strings = ( window.aswcAdmin && window.aswcAdmin.strings ) || {};

		render();

		questionField.addEventListener( 'input', render );
		repeater.addEventListener( 'input', render );
		if ( enabledField ) {
			enabledField.addEventListener( 'change', render );
		}
		if ( otherField ) {
			otherField.addEventListener( 'change', render );
		}

		// Catches add/remove/reorder, which change the DOM but don't
		// fire native `input`/`change` events on the repeater itself.
		new MutationObserver( render ).observe( repeater, { childList: true } );

		/**
		 * Reads current (possibly unsaved) form state and re-renders.
		 */
		function render() {
			preview.innerHTML = '';

			if ( enabledField && ! enabledField.checked ) {
				appendNote( strings.previewDisabled, 'aswc-preview-disabled' );
				return;
			}

			var question = questionField.value.trim();
			if ( ! question ) {
				appendNote( strings.previewNoQuestion, 'aswc-preview-empty' );
				return;
			}

			var labels = Array.prototype.map.call(
				repeater.querySelectorAll( '.aswc-option-row input[type="text"]' ),
				function ( input ) {
					return input.value.trim();
				}
			).filter( Boolean );

			if ( ! labels.length ) {
				appendNote( strings.previewNoOptions, 'aswc-preview-empty' );
				return;
			}

			var questionEl = document.createElement( 'p' );
			questionEl.className = 'aswc-survey-question';
			questionEl.textContent = question;
			preview.appendChild( questionEl );

			var optionsWrap = document.createElement( 'div' );
			optionsWrap.className = 'aswc-survey-options';
			preview.appendChild( optionsWrap );

			labels.forEach( function ( label ) {
				var button = document.createElement( 'button' );
				button.type = 'button';
				button.className = 'aswc-survey-option';
				button.textContent = label;
				button.addEventListener( 'click', function () {
					button.classList.toggle( 'aswc-survey-option--selected' );
				} );
				optionsWrap.appendChild( button );
			} );

			if ( otherField && otherField.checked ) {
				appendOtherButton( optionsWrap );
			}
		}

		/**
		 * @param {HTMLElement} optionsWrap Options container to append to.
		 */
		function appendOtherButton( optionsWrap ) {
			var otherWrap = null;
			var otherButton = document.createElement( 'button' );
			otherButton.type = 'button';
			otherButton.className = 'aswc-survey-option aswc-survey-option--other';
			otherButton.textContent = strings.other || 'Other';
			otherButton.addEventListener( 'click', function () {
				if ( otherWrap ) {
					otherWrap.hidden = ! otherWrap.hidden;
					return;
				}
				otherWrap = document.createElement( 'div' );
				otherWrap.className = 'aswc-survey-other';

				var input = document.createElement( 'input' );
				input.type = 'text';
				input.className = 'aswc-survey-other-input';
				input.placeholder = strings.otherPlaceholder || '';

				var submit = document.createElement( 'button' );
				submit.type = 'button';
				submit.className = 'aswc-survey-other-submit';
				submit.textContent = strings.submit || 'Submit';

				otherWrap.appendChild( input );
				otherWrap.appendChild( submit );
				preview.appendChild( otherWrap );
				input.focus();
			} );
			optionsWrap.appendChild( otherButton );
		}

		/**
		 * @param {string} text      Message to show.
		 * @param {string} className CSS class for the message.
		 */
		function appendNote( text, className ) {
			var note = document.createElement( 'p' );
			note.className = className;
			note.textContent = text || '';
			preview.appendChild( note );
		}
	}

	/**
	 * Confirms before following the "Delete all my data" link.
	 */
	function initDeleteConfirm() {
		document.addEventListener( 'click', function ( event ) {
			var target = event.target;
			if ( ! ( target instanceof Element ) ) {
				return;
			}
			var link = target.closest( '.aswc-delete-data' );
			if ( ! link ) {
				return;
			}
			var message = link.getAttribute( 'data-confirm' );
			if ( message && ! window.confirm( message ) ) { // eslint-disable-line no-alert
				event.preventDefault();
			}
		} );
	}

	/**
	 * Loads and renders the Dashboard tab (cards, table, Chart.js graphs).
	 */
	function initDashboard() {
		var root = document.querySelector( '.aswc-dashboard' );
		if ( ! root || typeof window.aswcAdmin === 'undefined' ) {
			return;
		}

		var strings = window.aswcAdmin.strings || {};
		var periodSelect = document.getElementById( 'aswc-period' );
		var cardResponses = document.getElementById( 'aswc-card-responses' );
		var cardRate = document.getElementById( 'aswc-card-rate' );
		var cardTopChannel = document.getElementById( 'aswc-card-top-channel' );
		var tableBody = document.getElementById( 'aswc-channel-table-body' );
		var responsesCanvas = document.getElementById( 'aswc-chart-responses' );
		var revenueCanvas = document.getElementById( 'aswc-chart-revenue' );
		var responsesChart = null;
		var revenueChart = null;

		if ( window.aswcAdmin.connected ) {
			load( periodSelect ? periodSelect.value : '30' );
		} else {
			showError();
		}

		if ( periodSelect ) {
			periodSelect.addEventListener( 'change', function () {
				load( periodSelect.value );
			} );
		}

		/**
		 * @param {string|number} days Number of days back from today.
		 */
		function load( days ) {
			var to = new Date();
			var from = new Date();
			from.setDate( to.getDate() - Number( days ) );

			var query = 'from=' + formatDate( from ) + '&to=' + formatDate( to );

			fetchJson( 'stats/summary?' + query )
				.then( renderSummary )
				.catch( showError );

			fetchJson( 'stats/channels?' + query )
				.then( renderChannels )
				.catch( showError );
		}

		/**
		 * @param {string} path Path relative to the REST proxy base.
		 * @return {Promise<Object>}
		 */
		function fetchJson( path ) {
			return fetch( window.aswcAdmin.restUrl + path, {
				headers: { 'X-WP-Nonce': window.aswcAdmin.nonce },
			} ).then( function ( response ) {
				if ( ! response.ok ) {
					throw new Error( 'aswc: stats request failed' );
				}
				return response.json();
			} );
		}

		/**
		 * @param {Date} date Date to format.
		 * @return {string} YYYY-MM-DD.
		 */
		function formatDate( date ) {
			var month = String( date.getMonth() + 1 ).padStart( 2, '0' );
			var day = String( date.getDate() ).padStart( 2, '0' );
			return date.getFullYear() + '-' + month + '-' + day;
		}

		/**
		 * @param {Object} data {responses_count, response_rate, top_channel, ...}
		 */
		function renderSummary( data ) {
			cardResponses.textContent = ( data && typeof data.responses_count === 'number' )
				? String( data.responses_count )
				: '–';
			cardRate.textContent = ( data && typeof data.response_rate === 'number' )
				? Math.round( data.response_rate * 100 ) + '%'
				: '–';
			cardTopChannel.textContent = ( data && data.top_channel ) ? data.top_channel : '–';
		}

		/**
		 * @param {Object} data {channels: [{channel, channel_label, responses, revenue, aov, share_of_responses}]}
		 */
		function renderChannels( data ) {
			var rows = ( data && Array.isArray( data.channels ) ) ? data.channels : [];
			renderTable( rows );
			renderCharts( rows );
		}

		/**
		 * @param {Array} rows Channel rows.
		 */
		function renderTable( rows ) {
			tableBody.innerHTML = '';

			if ( ! rows.length ) {
				var emptyRow = document.createElement( 'tr' );
				var emptyCell = document.createElement( 'td' );
				emptyCell.colSpan = 5;
				emptyCell.textContent = strings.noData || '';
				emptyRow.appendChild( emptyCell );
				tableBody.appendChild( emptyRow );
				return;
			}

			rows.forEach( function ( row ) {
				var tr = document.createElement( 'tr' );
				appendCell( tr, row.channel_label || row.channel || '' );
				appendCell( tr, typeof row.responses === 'number' ? row.responses : '' );
				appendCell(
					tr,
					typeof row.share_of_responses === 'number' ? Math.round( row.share_of_responses * 100 ) + '%' : ''
				);
				appendCell( tr, formatMoney( row.revenue ) );
				appendCell( tr, formatMoney( row.aov ) );
				tableBody.appendChild( tr );
			} );
		}

		/**
		 * @param {HTMLTableRowElement} tr    Row to append to.
		 * @param {string|number}       value Cell value.
		 */
		function appendCell( tr, value ) {
			var td = document.createElement( 'td' );
			td.textContent = ( value === null || typeof value === 'undefined' ) ? '' : String( value );
			tr.appendChild( td );
		}

		/**
		 * The API serializes Decimal amounts (revenue, aov) as JSON
		 * strings, not numbers, so this accepts either.
		 *
		 * @param {number|string} value Amount.
		 * @return {string}
		 */
		function formatMoney( value ) {
			var num = Number( value );
			return ( value !== null && typeof value !== 'undefined' && ! isNaN( num ) ) ? num.toFixed( 2 ) : '';
		}

		/**
		 * @param {Array} rows Channel rows.
		 */
		function renderCharts( rows ) {
			if ( typeof window.Chart === 'undefined' || ! responsesCanvas || ! revenueCanvas ) {
				return;
			}

			var labels = rows.map( function ( row ) {
				return row.channel_label || row.channel || '';
			} );
			var responsesData = rows.map( function ( row ) {
				return row.responses || 0;
			} );
			var revenueData = rows.map( function ( row ) {
				return Number( row.revenue ) || 0;
			} );

			if ( responsesChart ) {
				responsesChart.destroy();
			}
			if ( revenueChart ) {
				revenueChart.destroy();
			}

			var barOptions = {
				responsive: true,
				plugins: { legend: { display: false } },
				scales: { y: { beginAtZero: true } },
			};

			responsesChart = new window.Chart( responsesCanvas.getContext( '2d' ), {
				type: 'bar',
				data: { labels: labels, datasets: [ { label: strings.responses || '', data: responsesData } ] },
				options: barOptions,
			} );

			revenueChart = new window.Chart( revenueCanvas.getContext( '2d' ), {
				type: 'bar',
				data: { labels: labels, datasets: [ { label: strings.revenue || '', data: revenueData } ] },
				options: barOptions,
			} );
		}

		function showError() {
			cardResponses.textContent = '–';
			cardRate.textContent = '–';
			cardTopChannel.textContent = '–';
			tableBody.innerHTML = '';
			var tr = document.createElement( 'tr' );
			var td = document.createElement( 'td' );
			td.colSpan = 5;
			td.textContent = strings.loadError || '';
			tr.appendChild( td );
			tableBody.appendChild( tr );
		}
	}
} )();

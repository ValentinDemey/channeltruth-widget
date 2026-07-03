/**
 * ChannelTruth — front-end widget.
 *
 * Vanilla JS, no dependencies. Reads window.aswcSurveyConfig (localized
 * by PHP) and, if present, renders a one-question survey into the
 * matching container the PHP already printed on the page.
 *
 * Hard rule: this script must never break the order confirmation page.
 * Everything runs inside a top-level try/catch, network calls have a
 * hard timeout, and any failure just makes the widget disappear.
 */
( function () {
	'use strict';

	var container = null;

	try {
		var config = window.aswcSurveyConfig;

		if ( ! config || ! config.orderId || ! config.apiBase || ! config.siteId ) {
			return;
		}

		container = document.querySelector(
			'.aswc-survey-widget[data-aswc-order="' + config.orderId + '"]'
		);

		if ( ! container ) {
			return;
		}

		var storageKey = 'aswc_answered_' + config.orderId;

		try {
			if ( window.localStorage && window.localStorage.getItem( storageKey ) ) {
				// Already answered: remove the empty PHP-rendered container
				// rather than leaving an empty box on the page.
				removeElement( container );
				return;
			}
		} catch ( storageError ) {
			// Private browsing / disabled storage: proceed, just lose dedupe.
		}

		renderSurvey( container, config, storageKey );
	} catch ( fatalError ) {
		// Never let a widget bug touch the rest of the page.
		removeElement( container );
	}

	/**
	 * Removes an element from the page, if it's still attached.
	 *
	 * @param {HTMLElement|null} el Element to remove.
	 */
	function removeElement( el ) {
		if ( el && el.parentNode ) {
			el.parentNode.removeChild( el );
		}
	}

	/**
	 * Builds the survey UI inside the given container.
	 *
	 * @param {HTMLElement} container  Empty widget container from PHP.
	 * @param {Object}      config     Localized config.
	 * @param {string}      storageKey localStorage key for dedupe.
	 */
	function renderSurvey( container, config, storageKey ) {
		var strings = config.strings || {};

		container.classList.add( 'aswc-survey-widget--ready' );
		container.setAttribute( 'role', 'group' );
		container.setAttribute( 'aria-label', config.question || '' );

		var question = document.createElement( 'p' );
		question.className = 'aswc-survey-question';
		question.textContent = config.question || '';
		container.appendChild( question );

		var optionsWrap = document.createElement( 'div' );
		optionsWrap.className = 'aswc-survey-options';
		container.appendChild( optionsWrap );

		var otherWrap = null;
		var otherInput = null;

		( config.options || [] ).forEach( function ( option ) {
			if ( ! option || ! option.slug || ! option.label ) {
				return;
			}
			var button = document.createElement( 'button' );
			button.type = 'button';
			button.className = 'aswc-survey-option';
			button.textContent = option.label;
			button.addEventListener( 'click', function () {
				lockOptions();
				submitResponse( option.slug, option.label, null );
			} );
			optionsWrap.appendChild( button );
		} );

		if ( config.otherEnabled ) {
			var otherButton = document.createElement( 'button' );
			otherButton.type = 'button';
			otherButton.className = 'aswc-survey-option aswc-survey-option--other';
			otherButton.textContent = strings.other || 'Other';
			otherButton.addEventListener( 'click', function () {
				if ( otherWrap ) {
					otherWrap.hidden = ! otherWrap.hidden;
					if ( ! otherWrap.hidden && otherInput ) {
						otherInput.focus();
					}
					return;
				}
				otherWrap = buildOtherField( strings, function ( text ) {
					lockOptions();
					lockOther();
					submitResponse( 'other', 'Other', text );
				} );
				otherInput = otherWrap.querySelector( 'input' );
				container.appendChild( otherWrap );
				otherInput.focus();
			} );
			optionsWrap.appendChild( otherButton );
		}

		function lockOptions() {
			var buttons = optionsWrap.querySelectorAll( 'button' );
			for ( var i = 0; i < buttons.length; i++ ) {
				buttons[ i ].disabled = true;
			}
		}

		function lockOther() {
			if ( ! otherWrap ) {
				return;
			}
			var fields = otherWrap.querySelectorAll( 'button, input' );
			for ( var i = 0; i < fields.length; i++ ) {
				fields[ i ].disabled = true;
			}
		}

		/**
		 * Posts the answer to the external API with a hard 5s timeout.
		 *
		 * @param {string}      slug       Channel slug.
		 * @param {string}      label      Channel label.
		 * @param {string|null} otherText  Free-text answer, if any.
		 */
		function submitResponse( slug, label, otherText ) {
			var body = {
				site_id: config.siteId,
				order: {
					payload: config.payloadB64,
					signature: config.signature,
				},
				answer: {
					channel: slug,
					channel_label: label,
					other_text: otherText ? String( otherText ).slice( 0, 300 ) : null,
				},
			};

			var controller = ( typeof AbortController !== 'undefined' ) ? new AbortController() : null;
			var timeoutId = controller
				? setTimeout( function () {
					controller.abort();
				}, 5000 )
				: null;

			fetch( config.apiBase + '/v1/responses', {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify( body ),
				signal: controller ? controller.signal : undefined,
			} )
				.then( function ( response ) {
					if ( timeoutId ) {
						clearTimeout( timeoutId );
					}
					// 409 = the API already has an answer for this order;
					// treat exactly like success (see anti-duplicate rule).
					if ( response.status === 201 || response.status === 409 ) {
						markAnswered();
						showThanks();
					} else {
						hideWidget();
					}
				} )
				.catch( function () {
					if ( timeoutId ) {
						clearTimeout( timeoutId );
					}
					hideWidget();
				} );
		}

		function markAnswered() {
			try {
				window.localStorage.setItem( storageKey, '1' );
			} catch ( storageError ) {
				// Ignore — worst case the customer sees the survey again.
			}
		}

		function showThanks() {
			container.innerHTML = '';
			var thanks = document.createElement( 'p' );
			thanks.className = 'aswc-survey-thanks';
			thanks.setAttribute( 'role', 'status' );
			thanks.textContent = strings.thanks || '';
			container.appendChild( thanks );
		}

		function hideWidget() {
			removeElement( container );
		}
	}

	/**
	 * Builds the "Other" free-text field + submit button.
	 *
	 * @param {Object}   strings  Localized strings.
	 * @param {Function} onSubmit Called with the trimmed text on submit.
	 * @return {HTMLElement}
	 */
	function buildOtherField( strings, onSubmit ) {
		var wrap = document.createElement( 'div' );
		wrap.className = 'aswc-survey-other';

		var input = document.createElement( 'input' );
		input.type = 'text';
		input.className = 'aswc-survey-other-input';
		input.placeholder = strings.otherPlaceholder || '';
		input.setAttribute( 'aria-label', strings.other || 'Other' );
		input.maxLength = 300;

		var submit = document.createElement( 'button' );
		submit.type = 'button';
		submit.className = 'aswc-survey-other-submit';
		submit.textContent = strings.submit || 'Submit';
		submit.addEventListener( 'click', function () {
			onSubmit( input.value.trim() );
		} );

		input.addEventListener( 'keydown', function ( event ) {
			if ( event.key === 'Enter' ) {
				event.preventDefault();
				onSubmit( input.value.trim() );
			}
		} );

		wrap.appendChild( input );
		wrap.appendChild( submit );

		return wrap;
	}
} )();

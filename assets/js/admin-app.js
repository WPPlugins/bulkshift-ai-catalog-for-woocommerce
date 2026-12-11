( function ( wp ) {
	'use strict';

	var el = wp.element.createElement;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var useRef = wp.element.useRef;
	var components = wp.components;
	var Button = components.Button;
	var Card = components.Card;
	var CardHeader = components.CardHeader;
	var CardBody = components.CardBody;
	var CardFooter = components.CardFooter;
	var CheckboxControl = components.CheckboxControl;
	var Flex = components.Flex;
	var FlexBlock = components.FlexBlock;
	var FlexItem = components.FlexItem;
	var Notice = components.Notice;
	var SearchControl = components.SearchControl;
	var SelectControl = components.SelectControl;
	var CustomSelectControl = components.CustomSelectControl;
	var Spinner = components.Spinner;
	var TabPanel = components.TabPanel;
	var TextControl = components.TextControl;
	var ToggleControl = components.ToggleControl;
	var HStack = components.__experimentalHStack || function ( props ) {
		var clean = Object.assign( {}, props );
		var alignment = clean.alignment;
		var spacing = clean.spacing;
		delete clean.alignment;
		delete clean.spacing;
		var align = clean.align || 'center';
		var justify = clean.justify || 'flex-start';
		if ( alignment === 'bottomLeft' ) {
			align = 'flex-end';
			justify = 'flex-start';
		} else if ( alignment === 'left' ) {
			align = 'center';
			justify = 'flex-start';
		} else if ( alignment === 'edge' ) {
			align = 'center';
			justify = 'space-between';
		}
		return el(
			Flex,
			Object.assign(
				{
					gap: spacing !== undefined ? spacing : 2,
					align: align,
					justify: justify
				},
				clean
			)
		);
	};
	var VStack = components.__experimentalVStack || function ( props ) {
		var clean = Object.assign( {}, props );
		var spacing = clean.spacing;
		delete clean.spacing;
		delete clean.alignment;
		return el(
			Flex,
			Object.assign(
				{
					direction: 'column',
					align: 'stretch',
					gap: spacing !== undefined ? spacing : 3
				},
				clean
			)
		);
	};
	var Grid = components.__experimentalGrid || function ( props ) {
		return el(
			'div',
			{
				className: props.className,
				style: props.style
			},
			props.children
		);
	};
	var Heading = components.__experimentalHeading || function ( props ) {
		var tag = 'h' + ( props.level || 2 );
		return el( tag, { className: props.className, style: props.style }, props.children );
	};
	var Text = components.__experimentalText || function ( props ) {
		var tag = props.as || 'span';
		return el( tag, { className: props.className, style: props.style }, props.children );
	};
	var apiFetch = wp.apiFetch;
	var __ = wp.i18n.__;
	var _n = wp.i18n._n;
	var sprintf = wp.i18n.sprintf;

	var config = window.bulkshiftAiConfig || {};
	var ns = '/' + ( config.restNamespace || 'bulkshift-ai/v1' );

	/**
	 * Returns registered admin tabs after applying extension filters.
	 *
	 * @param {Object} environment Current environment status payload.
	 * @return {Array} Tab definition objects.
	 */
	function getAdminTabs( environment ) {
		var baseTabs = [
			{ name: 'audit', title: __( 'Audit & Diff Batch Fixer', 'bulkshift-ai-catalog-for-woocommerce' ) },
			{ name: 'snapshots', title: __( 'Rollback History', 'bulkshift-ai-catalog-for-woocommerce' ) },
			{ name: 'settings', title: __( 'Settings', 'bulkshift-ai-catalog-for-woocommerce' ) }
		];
		var filteredTabs = wp.hooks.applyFilters( 'bulkshift_ai_admin_tabs', baseTabs, { environment: environment || {} } );
		if ( ! Array.isArray( filteredTabs ) || filteredTabs.length === 0 ) {
			return baseTabs;
		}
		return filteredTabs;
	}

	/**
	 * Reads the active admin tab slug from the URL query string.
	 *
	 * @param {Array} allowedSlugs Registered tab slugs.
	 * @return {string} Validated tab slug, defaulting to 'audit'.
	 */
	function getTabFromUrl( allowedSlugs ) {
		var validSlugs = Array.isArray( allowedSlugs ) ? allowedSlugs : [ 'audit', 'snapshots', 'settings' ];
		try {
			var params = new URLSearchParams( window.location.search );
			var candidate = params.get( 'tab' );
			if ( candidate && validSlugs.indexOf( candidate ) !== -1 ) {
				return candidate;
			}
		} catch ( e ) {
			// Fall back cleanly if URLSearchParams is unavailable.
		}
		return 'audit';
	}

	/**
	 * Syncs the selected tab into the URL query string without polluting browser history.
	 *
	 * @param {string} tabName      Selected tab slug.
	 * @param {Array}  allowedSlugs Registered tab slugs.
	 */
	function syncTabToUrl( tabName, allowedSlugs ) {
		var validSlugs = Array.isArray( allowedSlugs ) ? allowedSlugs : [ 'audit', 'snapshots', 'settings' ];
		if ( ! window.history || typeof window.history.replaceState !== 'function' ) {
			return;
		}
		try {
			var url = new URL( window.location.href );
			if ( tabName && tabName !== 'audit' && validSlugs.indexOf( tabName ) !== -1 ) {
				url.searchParams.set( 'tab', tabName );
			} else {
				url.searchParams.delete( 'tab' );
			}
			if ( url.href !== window.location.href ) {
				window.history.replaceState( null, '', url.toString() );
			}
		} catch ( e ) {
			// Ignore restricted URL environments.
		}
	}

	function formatApiError( err, fallback ) {
		var raw = err && err.message ? String( err.message ) : '';
		var clean = raw.replace( /<[^>]*>/g, ' ' ).replace( /\s+/g, ' ' ).trim();
		return clean || fallback;
	}

	function App() {
		var envState = useState( config.environment || {} );
		var environment = envState[0];
		var setEnvironment = envState[1];

		var tabs = getAdminTabs( environment );
		var allowedTabSlugs = tabs.map( function ( t ) { return t.name; } );

		var initialTab = useState( function () {
			return getTabFromUrl( allowedTabSlugs );
		} )[0];
		var activeTabRef = useRef( initialTab );

		var summaryState = useState( config.summary || {} );
		var summary = summaryState[0];
		var setSummary = summaryState[1];

		var defaultTargetType = ( ( config.environment || {} ).woocommerce_active && config.canEditProducts )
			? 'product'
			: 'media';
		var typeState = useState( defaultTargetType );
		var targetType = typeState[0];
		var setTargetType = typeState[1];

		var filterState = useState( 'needs_work' );
		var filter = filterState[0];
		var setFilter = filterState[1];

		var searchState = useState( '' );
		var search = searchState[0];
		var setSearch = searchState[1];

		var activeSearchState = useState( '' );
		var activeSearch = activeSearchState[0];
		var setActiveSearch = activeSearchState[1];

		var pageState = useState( 1 );
		var page = pageState[0];
		var setPage = pageState[1];

		var itemsState = useState( [] );
		var items = itemsState[0];
		var setItems = itemsState[1];

		var totalItemsState = useState( 0 );
		var totalItems = totalItemsState[0];
		var setTotalItems = totalItemsState[1];

		var totalPagesState = useState( 1 );
		var totalPages = totalPagesState[0];
		var setTotalPages = totalPagesState[1];

		var selectedState = useState( [] );
		var selectedIds = selectedState[0];
		var setSelectedIds = selectedState[1];

		var proposalsState = useState( {} );
		var proposalsById = proposalsState[0];
		var setProposalsById = proposalsState[1];
		var proposalsRef = useRef( {} );

		var inlineDraftsState = useState( {} );
		var inlineDrafts = inlineDraftsState[0];
		var setInlineDrafts = inlineDraftsState[1];
		var inlineDraftsRef = useRef( {} );
		var actionToolbarRef = useRef( null );

		function updateProposalsState( nextMap ) {
			proposalsRef.current = nextMap;
			setProposalsById( nextMap );
		}

		function updateInlineDraftsState( nextMap ) {
			inlineDraftsRef.current = nextMap;
			setInlineDrafts( nextMap );
		}

		var snapshotsState = useState( [] );
		var snapshots = snapshotsState[0];
		var setSnapshots = snapshotsState[1];

		var settingsState = useState( config.settings || {} );
		var settings = settingsState[0];
		var setSettings = settingsState[1];

		var loadingState = useState( false );
		var isLoading = loadingState[0];
		var setIsLoading = loadingState[1];

		var workingState = useState( false );
		var isWorking = workingState[0];
		var setIsWorking = workingState[1];

		var noticeState = useState( null );
		var notice = noticeState[0];
		var setNotice = noticeState[1];

		var auditSeqRef = useRef( 0 );

		function loadAudit( nextType, nextFilter, nextSearch, nextPage ) {
			var seq = ++auditSeqRef.current;
			setIsLoading( true );
			var qs = '?type=' + encodeURIComponent( nextType ) +
				'&filter=' + encodeURIComponent( nextFilter ) +
				'&search=' + encodeURIComponent( nextSearch ) +
				'&page=' + encodeURIComponent( String( nextPage ) ) +
				'&per_page=20';

			apiFetch( { path: ns + '/audit' + qs } )
				.then( function ( res ) {
					if ( seq !== auditSeqRef.current ) {
						return;
					}
					if ( res.summary ) {
						setSummary( res.summary );
					}
					if ( res.data ) {
						var respTotalPages = res.data.total_pages || 0;
						if ( respTotalPages > 0 && nextPage > respTotalPages ) {
							setPage( respTotalPages );
							return;
						}
						var loadedItems = res.data.items || [];
						setItems( loadedItems );
						setTotalItems( res.data.total || 0 );
						setTotalPages( Math.max( 1, respTotalPages ) );
						setSelectedIds(
							loadedItems
								.filter( function ( it ) {
									var pRow = proposalsRef.current[ it.id ];
									return inlineDraftsRef.current[ it.id ] !== undefined || ( pRow && ! pRow.error );
								} )
								.map( function ( it ) { return it.id; } )
						);
						return;
					}
					setSelectedIds( [] );
				} )
				.catch( function ( err ) {
					if ( seq !== auditSeqRef.current ) {
						return;
					}
					setNotice( { status: 'error', text: formatApiError( err, __( 'Failed to load readiness audit.', 'bulkshift-ai-catalog-for-woocommerce' ) ) } );
				} )
				.finally( function () {
					if ( seq === auditSeqRef.current ) {
						setIsLoading( false );
					}
				} );
		}

		function loadSnapshots() {
			apiFetch( { path: ns + '/snapshots?page=1&per_page=25' } )
				.then( function ( res ) {
					setSnapshots( res.items || [] );
				} )
				.catch( function () {
					// Ignore silently on initial passive load.
				} );
		}

		function refreshStatus() {
			apiFetch( { path: ns + '/status' } )
				.then( function ( res ) {
					if ( res.environment ) {
						setEnvironment( res.environment );
					}
					if ( res.summary ) {
						setSummary( res.summary );
					}
				} )
				.catch( function () {
					// Keep existing status values if passive refresh fails.
				} );
		}

		useEffect( function () {
			loadAudit( targetType, filter, activeSearch, page );
		}, [ targetType, filter, activeSearch, page ] );

		useEffect( function () {
			syncTabToUrl( initialTab, allowedTabSlugs );
			loadSnapshots();
		}, [] );

		function triggerSearch( nextTerm ) {
			var term = nextTerm !== undefined ? nextTerm : search;
			if ( page !== 1 || activeSearch !== term ) {
				setPage( 1 );
				setActiveSearch( term );
			} else {
				loadAudit( targetType, filter, term, 1 );
			}
		}

		function handleSearchInputChange( nextVal ) {
			var val = nextVal || '';
			setSearch( val );
			if ( val === '' && activeSearch !== '' ) {
				setPage( 1 );
				setActiveSearch( '' );
			}
		}

		function toggleSelectAll( checked ) {
			if ( checked ) {
				setSelectedIds( items.map( function ( it ) { return it.id; } ) );
			} else {
				setSelectedIds( [] );
			}
		}

		function toggleItem( id, checked ) {
			setSelectedIds( function ( prev ) {
				var exists = prev.indexOf( id ) !== -1;
				if ( checked && ! exists ) {
					return prev.concat( [ id ] );
				}
				if ( ! checked && exists ) {
					return prev.filter( function ( x ) { return x !== id; } );
				}
				return prev;
			} );
		}

		function applyMediaDraftValue( item, nextVal ) {
			var baseAlt = ( item.current_values && item.current_values.alt_text ) || '';
			var existingProposal = proposalsRef.current[ item.id ];

			if ( existingProposal && ! existingProposal.error && existingProposal.proposals ) {
				updateProposalField( item.id, 'alt_text', nextVal );
				toggleItem( item.id, true );
				return;
			}

			if ( existingProposal && existingProposal.error ) {
				var cleanedProposals = Object.assign( {}, proposalsRef.current );
				delete cleanedProposals[ item.id ];
				updateProposalsState( cleanedProposals );
			}

			var nextDrafts = Object.assign( {}, inlineDraftsRef.current );
			if ( nextVal === baseAlt ) {
				delete nextDrafts[ item.id ];
				updateInlineDraftsState( nextDrafts );
				toggleItem( item.id, false );
				return;
			}

			nextDrafts[ item.id ] = {
				value: nextVal,
				original: baseAlt
			};
			updateInlineDraftsState( nextDrafts );
			toggleItem( item.id, true );
		}

		function resetMediaDraft( itemId ) {
			if ( inlineDraftsRef.current[ itemId ] !== undefined ) {
				var nextDrafts = Object.assign( {}, inlineDraftsRef.current );
				delete nextDrafts[ itemId ];
				updateInlineDraftsState( nextDrafts );
			}
			toggleItem( itemId, false );
		}

		function clearRowProposal( itemId ) {
			if ( proposalsRef.current[ itemId ] !== undefined ) {
				var nextMap = Object.assign( {}, proposalsRef.current );
				delete nextMap[ itemId ];
				updateProposalsState( nextMap );
			}
		}

		function handleBulkFillFromFilename() {
			if ( targetType !== 'media' || ! selectedIds.length ) {
				return;
			}
			var nextDrafts = Object.assign( {}, inlineDraftsRef.current );
			var nextProposals = Object.assign( {}, proposalsRef.current );
			var proposalsChanged = false;
			var filledCount = 0;

			items.forEach( function ( item ) {
				if ( selectedIds.indexOf( item.id ) === -1 || ! item.humanized_filename ) {
					return;
				}
				var pRow = nextProposals[ item.id ];
				if ( pRow && ! pRow.error && pRow.proposals ) {
					nextProposals[ item.id ] = Object.assign( {}, pRow, {
						proposals: pRow.proposals.map( function ( p ) {
							return p.field_key === 'alt_text'
								? Object.assign( {}, p, { new_value: item.humanized_filename } )
								: p;
						} )
					} );
					proposalsChanged = true;
					filledCount++;
					return;
				}

				if ( pRow && pRow.error ) {
					delete nextProposals[ item.id ];
					proposalsChanged = true;
				}

				var baseAlt = ( item.current_values && item.current_values.alt_text ) || '';
				if ( item.humanized_filename === baseAlt ) {
					delete nextDrafts[ item.id ];
				} else {
					nextDrafts[ item.id ] = {
						value: item.humanized_filename,
						original: baseAlt
					};
					filledCount++;
				}
			} );

			if ( proposalsChanged ) {
				updateProposalsState( nextProposals );
			}
			updateInlineDraftsState( nextDrafts );

			if ( filledCount > 0 ) {
				setNotice( {
					status: 'info',
					text: sprintf(
						/* translators: %d: Number of items populated from filenames. */
						_n( 'Populated %d draft from attachment filename. Review and click Approve & Apply Selected to save.', 'Populated %d drafts from attachment filenames. Review and click Approve & Apply Selected to save.', filledCount, 'bulkshift-ai-catalog-for-woocommerce' ),
						filledCount
					)
				} );
			} else {
				setNotice( {
					status: 'warning',
					text: __( 'Selected items already match their filename text or have no filename available.', 'bulkshift-ai-catalog-for-woocommerce' )
				} );
			}
		}

		function handleDiscardAllDrafts() {
			updateInlineDraftsState( {} );
			updateProposalsState( {} );
			setSelectedIds( [] );
			setNotice( null );
		}

		function getApplicableBatch() {
			var payloadItems = [];
			var hasAiProposal = false;

			selectedIds.forEach( function ( id ) {
				var row = proposalsById[ id ];
				if ( row && ! row.error && row.proposals ) {
					if ( row.type && row.type !== targetType ) {
						return;
					}
					var changes = {};
					row.proposals.forEach( function ( p ) {
						if ( p.new_value !== undefined && p.new_value !== p.old_value ) {
							changes[ p.field_key ] = p.new_value;
						}
					} );
					if ( Object.keys( changes ).length > 0 ) {
						hasAiProposal = true;
						payloadItems.push( { id: id, changes: changes } );
					}
					return;
				}

				if ( targetType === 'media' && inlineDrafts[ id ] !== undefined ) {
					var draft = inlineDrafts[ id ];
					if ( draft && draft.value !== undefined && draft.value !== draft.original ) {
						payloadItems.push( {
							id: id,
							changes: { alt_text: draft.value }
						} );
					}
				}
			} );

			return {
				items: payloadItems,
				hasAiProposal: hasAiProposal
			};
		}

		function handlePreviewSelected() {
			if ( ! selectedIds.length ) {
				return;
			}
			setIsWorking( true );
			setNotice( null );

			apiFetch( {
				path: ns + '/preview',
				method: 'POST',
				data: {
					type: targetType,
					ids: selectedIds
				}
			} )
				.then( function ( res ) {
					var returnedItems = res.items || [];
					var nextMap = Object.assign( {}, proposalsRef.current );
					var nextDrafts = Object.assign( {}, inlineDraftsRef.current );
					var draftsChanged = false;
					var errCount = 0;
					var successCount = 0;

					returnedItems.forEach( function ( row ) {
						nextMap[ row.id ] = row;
						if ( row.error ) {
							errCount++;
						} else {
							successCount++;
							if ( nextDrafts[ row.id ] !== undefined ) {
								delete nextDrafts[ row.id ];
								draftsChanged = true;
							}
						}
					} );

					updateProposalsState( nextMap );
					if ( draftsChanged ) {
						updateInlineDraftsState( nextDrafts );
					}
					if ( errCount > 0 && successCount === 0 ) {
						setNotice( {
							status: 'error',
							text: __( 'AI proposal generation failed for all selected items. Configure or verify your AI provider in Settings > Connectors and try again.', 'bulkshift-ai-catalog-for-woocommerce' )
						} );
					} else if ( errCount > 0 ) {
						setNotice( { status: 'warning', text: __( 'Generated proposals with some provider warnings. Review each item row below.', 'bulkshift-ai-catalog-for-woocommerce' ) } );
					} else {
						setNotice( { status: 'success', text: __( 'AI proposals ready for review. Edit any field before applying.', 'bulkshift-ai-catalog-for-woocommerce' ) } );
					}
				} )
				.catch( function ( err ) {
					setNotice( { status: 'error', text: formatApiError( err, __( 'Preview generation failed.', 'bulkshift-ai-catalog-for-woocommerce' ) ) } );
				} )
				.finally( function () {
					setIsWorking( false );
				} );
		}

		function updateProposalField( objectId, fieldKey, newValue ) {
			var row = proposalsRef.current[ objectId ];
			if ( ! row || ! row.proposals ) {
				return;
			}
			var updatedProposals = row.proposals.map( function ( p ) {
				if ( p.field_key === fieldKey ) {
					return Object.assign( {}, p, { new_value: newValue } );
				}
				return p;
			} );
			var nextMap = Object.assign( {}, proposalsRef.current );
			nextMap[ objectId ] = Object.assign( {}, row, { proposals: updatedProposals } );
			updateProposalsState( nextMap );
		}

		function handleApplySelected() {
			var batch = getApplicableBatch();
			var payloadItems = batch.items;

			if ( ! payloadItems.length ) {
				setNotice( { status: 'warning', text: __( 'Edit alt text inline or generate AI proposals for checked rows before applying.', 'bulkshift-ai-catalog-for-woocommerce' ) } );
				return;
			}

			setIsWorking( true );
			apiFetch( {
				path: ns + '/apply',
				method: 'POST',
				data: {
					type: targetType,
					items: payloadItems,
					provider_model: batch.hasAiProposal ? 'wp-ai-client' : 'manual-inline'
				}
			} )
				.then( function ( res ) {
					setNotice( {
						status: 'success',
						text: sprintf(
							/* translators: %s: Snapshot batch ID. */
							__( 'Applied changes with 1-click rollback snapshot: %s', 'bulkshift-ai-catalog-for-woocommerce' ),
							res.batch_id || ''
						)
					} );
					var nextMap = Object.assign( {}, proposalsRef.current );
					var nextDrafts = Object.assign( {}, inlineDraftsRef.current );
					payloadItems.forEach( function ( item ) {
						delete nextMap[ item.id ];
						delete nextDrafts[ item.id ];
					} );
					updateProposalsState( nextMap );
					updateInlineDraftsState( nextDrafts );
					loadAudit( targetType, filter, activeSearch, page );
					loadSnapshots();
					refreshStatus();
				} )
				.catch( function ( err ) {
					setNotice( { status: 'error', text: formatApiError( err, __( 'Failed to apply approved changes.', 'bulkshift-ai-catalog-for-woocommerce' ) ) } );
				} )
				.finally( function () {
					setIsWorking( false );
				} );
		}

		function handleRollback( batchId ) {
			setIsWorking( true );
			apiFetch( {
				path: ns + '/snapshots/' + encodeURIComponent( batchId ) + '/rollback',
				method: 'POST'
			} )
				.then( function ( res ) {
					setNotice( {
						status: 'success',
						text: sprintf(
							/* translators: %s: Snapshot batch ID. */
							__( 'Restored original values for batch %s', 'bulkshift-ai-catalog-for-woocommerce' ),
							res.batch_id || ''
						)
					} );
					loadSnapshots();
					loadAudit( targetType, filter, activeSearch, page );
					refreshStatus();
				} )
				.catch( function ( err ) {
					setNotice( { status: 'error', text: formatApiError( err, __( 'Rollback failed.', 'bulkshift-ai-catalog-for-woocommerce' ) ) } );
				} )
				.finally( function () {
					setIsWorking( false );
				} );
		}

		function handleSaveSettings( evt ) {
			evt.preventDefault();
			setIsWorking( true );
			var parsedMaxAlt = parseInt( String( settings.max_alt_length === undefined ? '' : settings.max_alt_length ), 10 );
			var payloadSettings = Object.assign( {}, settings, {
				max_alt_length: Number.isNaN( parsedMaxAlt ) ? 125 : Math.max( 40, Math.min( 250, parsedMaxAlt ) )
			} );
			apiFetch( {
				path: ns + '/settings',
				method: 'POST',
				data: payloadSettings
			} )
				.then( function ( updated ) {
					setSettings( updated );
					setNotice( { status: 'success', text: __( 'Settings saved.', 'bulkshift-ai-catalog-for-woocommerce' ) } );
				} )
				.catch( function ( err ) {
					setNotice( { status: 'error', text: formatApiError( err, __( 'Failed to save settings.', 'bulkshift-ai-catalog-for-woocommerce' ) ) } );
				} )
				.finally( function () {
					setIsWorking( false );
				} );
		}

		var mediaStats = summary.media || {};
		var wooStats = summary.woocommerce || {};
		var allSelected = items.length > 0 && items.every( function ( it ) { return selectedIds.indexOf( it.id ) !== -1; } );
		var applicableBatch = getApplicableBatch();
		var applicableItems = applicableBatch.items;
		var canApplySelected = ! isWorking && applicableItems.length > 0;
		var hasAnyPendingEdits = Object.keys( inlineDrafts ).length > 0 || Object.keys( proposalsById ).length > 0;

		useEffect( function () {
			var bar = actionToolbarRef.current;
			if ( ! bar || 'focusGroup' in HTMLElement.prototype ) {
				return;
			}
			var buttons = Array.prototype.slice.call( bar.querySelectorAll( 'button' ) );
			if ( ! buttons.length ) {
				return;
			}
			if ( ! buttons.some( function ( btn ) { return btn.tabIndex === 0; } ) ) {
				buttons.forEach( function ( btn, idx ) {
					btn.tabIndex = idx === 0 ? 0 : -1;
				} );
			}
			function onFocusIn( evt ) {
				var idx = buttons.indexOf( evt.target );
				if ( idx === -1 ) {
					return;
				}
				buttons.forEach( function ( btn, i ) {
					btn.tabIndex = i === idx ? 0 : -1;
				} );
			}
			function onKeyDown( evt ) {
				var idx = buttons.indexOf( evt.target );
				if ( idx === -1 ) {
					return;
				}
				var rtl = window.getComputedStyle( bar ).direction === 'rtl';
				var nextKey = rtl ? 'ArrowLeft' : 'ArrowRight';
				var prevKey = rtl ? 'ArrowRight' : 'ArrowLeft';
				var nextIdx = -1;
				if ( evt.key === nextKey ) {
					nextIdx = ( idx + 1 ) % buttons.length;
				} else if ( evt.key === prevKey ) {
					nextIdx = ( idx - 1 + buttons.length ) % buttons.length;
				} else if ( evt.key === 'Home' ) {
					nextIdx = 0;
				} else if ( evt.key === 'End' ) {
					nextIdx = buttons.length - 1;
				} else {
					return;
				}
				evt.preventDefault();
				buttons.forEach( function ( btn, i ) {
					btn.tabIndex = i === nextIdx ? 0 : -1;
				} );
				buttons[ nextIdx ].focus();
			}
			bar.addEventListener( 'focusin', onFocusIn );
			bar.addEventListener( 'keydown', onKeyDown );
			return function () {
				bar.removeEventListener( 'focusin', onFocusIn );
				bar.removeEventListener( 'keydown', onKeyDown );
			};
		}, [ targetType, hasAnyPendingEdits ] );

		function renderAuditTab() {
			var filterOptions = targetType === 'media'
				? [
					{ label: __( 'Needs Work (Missing or Weak Alt)', 'bulkshift-ai-catalog-for-woocommerce' ), value: 'needs_work' },
					{ label: __( 'Missing Alt Only', 'bulkshift-ai-catalog-for-woocommerce' ), value: 'missing_alt' },
					{ label: __( 'Weak / Filename Alt', 'bulkshift-ai-catalog-for-woocommerce' ), value: 'weak_alt' },
					{ label: __( 'Attached / Used Images', 'bulkshift-ai-catalog-for-woocommerce' ), value: 'attached' },
					{ label: __( 'Unattached Media', 'bulkshift-ai-catalog-for-woocommerce' ), value: 'unattached' },
					{ label: __( 'Ready', 'bulkshift-ai-catalog-for-woocommerce' ), value: 'ready' },
					{ label: __( 'All Images', 'bulkshift-ai-catalog-for-woocommerce' ), value: 'all' }
				]
				: [
					{ label: __( 'Needs Work', 'bulkshift-ai-catalog-for-woocommerce' ), value: 'needs_work' },
					{ label: __( 'Missing Short Copy', 'bulkshift-ai-catalog-for-woocommerce' ), value: 'missing_copy' },
					{ label: __( 'Missing Image Alt', 'bulkshift-ai-catalog-for-woocommerce' ), value: 'missing_alt' },
					{ label: __( 'Ready', 'bulkshift-ai-catalog-for-woocommerce' ), value: 'ready' },
					{ label: __( 'All Products', 'bulkshift-ai-catalog-for-woocommerce' ), value: 'all' }
				];

			return el(
				VStack,
				{ spacing: 4 },
				el(
					Card,
					null,
					el(
						CardBody,
						null,
						el(
							'div',
							{ className: 'bulkshift-ai-filter-bar' },
							el(
								'div',
								{ className: 'bulkshift-ai-toolbar-scope', role: 'group', 'aria-label': __( 'Catalog source', 'bulkshift-ai-catalog-for-woocommerce' ) },
								el(
									Button,
									{
										variant: targetType === 'product' ? 'primary' : 'secondary',
										__next40pxDefaultSize: true,
										'aria-pressed': targetType === 'product',
										disabled: ! environment.woocommerce_active || ! config.canEditProducts,
										onClick: function () { setTargetType( 'product' ); setFilter( 'needs_work' ); setPage( 1 ); }
									},
									environment.woocommerce_active
										? __( 'WooCommerce Catalog', 'bulkshift-ai-catalog-for-woocommerce' )
										: __( 'WooCommerce (Inactive)', 'bulkshift-ai-catalog-for-woocommerce' )
								),
								el(
									Button,
									{
										variant: targetType === 'media' ? 'primary' : 'secondary',
										__next40pxDefaultSize: true,
										'aria-pressed': targetType === 'media',
										disabled: config.canUploadFiles === false,
										onClick: function () { setTargetType( 'media' ); setFilter( 'needs_work' ); setPage( 1 ); }
									},
									__( 'Media Library', 'bulkshift-ai-catalog-for-woocommerce' )
								)
							),
							el(
								'div',
								{ className: 'bulkshift-ai-toolbar-query' },
								el(
									'div',
									{ className: 'bulkshift-ai-toolbar-select' },
									CustomSelectControl
										? el( CustomSelectControl, {
											label: __( 'Filter items', 'bulkshift-ai-catalog-for-woocommerce' ),
											hideLabelFromVision: true,
											options: filterOptions.map( function ( opt ) {
												return { key: opt.value, name: opt.label };
											} ),
											value: ( function () {
												var match = filterOptions.filter( function ( opt ) { return opt.value === filter; } )[0] || filterOptions[0];
												return { key: match.value, name: match.label };
											}() ),
											onChange: function ( change ) {
												if ( change && change.selectedItem && change.selectedItem.key ) {
													setFilter( change.selectedItem.key );
													setPage( 1 );
												}
											}
										} )
										: el( SelectControl, {
											label: __( 'Filter items', 'bulkshift-ai-catalog-for-woocommerce' ),
											hideLabelFromVision: true,
											value: filter,
											options: filterOptions,
											__next40pxDefaultSize: true,
											__nextHasNoMarginBottom: true,
											onChange: function ( val ) { setFilter( val ); setPage( 1 ); }
										} )
								),
								el(
									'div',
									{ className: 'bulkshift-ai-toolbar-search-group' },
									el(
										'div',
										{ className: 'bulkshift-ai-toolbar-search' },
										el( SearchControl, {
											label: __( 'Search items', 'bulkshift-ai-catalog-for-woocommerce' ),
											placeholder: __( 'Search...', 'bulkshift-ai-catalog-for-woocommerce' ),
											value: search,
											__next40pxDefaultSize: true,
											__nextHasNoMarginBottom: true,
											onChange: handleSearchInputChange,
											onKeyDown: function ( evt ) {
												if ( evt.key === 'Enter' ) {
													evt.preventDefault();
													triggerSearch( search );
												}
											}
										} )
									),
									el(
										Button,
										{
											variant: 'secondary',
											__next40pxDefaultSize: true,
											onClick: function () { triggerSearch( search ); }
										},
										__( 'Search', 'bulkshift-ai-catalog-for-woocommerce' )
									)
								)
							)
						)
					)
				),
				el(
					Card,
					null,
					el(
						CardHeader,
						null,
						el(
							'div',
							{ className: 'bulkshift-ai-table-bar' },
							el(
								'div',
								{ className: 'bulkshift-ai-table-summary' },
								el(
									Text,
									{ variant: 'muted', className: 'bulkshift-ai-muted' },
									applicableItems.length > 0
										? sprintf(
											/* translators: %d: Number of modified items ready to apply. */
											_n( '%d edited item ready to apply cleanly with rollback.', '%d edited items ready to apply cleanly with rollback.', applicableItems.length, 'bulkshift-ai-catalog-for-woocommerce' ),
											applicableItems.length
										)
										: ( targetType === 'media'
											? __( 'Edit alt text directly inline, populate from filenames, or generate AI proposals.', 'bulkshift-ai-catalog-for-woocommerce' )
											: __( 'Select products and generate AI catalog proposals.', 'bulkshift-ai-catalog-for-woocommerce' ) )
								)
							),
							el(
								'div',
								{
									ref: actionToolbarRef,
									role: 'toolbar',
									'aria-label': __( 'Batch enrichment actions', 'bulkshift-ai-catalog-for-woocommerce' ),
									focusgroup: 'toolbar wrap',
									className: 'bulkshift-ai-action-toolbar'
								},
								targetType === 'media'
									? el(
										Button,
										{
											variant: 'secondary',
											__next40pxDefaultSize: true,
											accessibleWhenDisabled: true,
											disabled: isWorking || ! selectedIds.length,
											onClick: function () {
												if ( ! isWorking && selectedIds.length ) {
													handleBulkFillFromFilename();
												}
											}
										},
										selectedIds.length
											? sprintf(
												/* translators: %d: Number of selected items. */
												__( 'Fill from Filename (%d)', 'bulkshift-ai-catalog-for-woocommerce' ),
												selectedIds.length
											)
											: __( 'Fill from Filename', 'bulkshift-ai-catalog-for-woocommerce' )
									)
									: null,
								hasAnyPendingEdits
									? el(
										Button,
										{
											variant: 'tertiary',
											__next40pxDefaultSize: true,
											accessibleWhenDisabled: true,
											disabled: isWorking,
											onClick: function () {
												if ( ! isWorking ) {
													handleDiscardAllDrafts();
												}
											}
										},
										__( 'Discard Edits', 'bulkshift-ai-catalog-for-woocommerce' )
									)
									: null,
								el(
									Button,
									{
										variant: 'secondary',
										__next40pxDefaultSize: true,
										accessibleWhenDisabled: true,
										disabled: isWorking || ! selectedIds.length,
										onClick: function () {
											if ( ! isWorking && selectedIds.length ) {
												handlePreviewSelected();
											}
										}
									},
									selectedIds.length
										? sprintf(
											/* translators: %d: Number of selected items. */
											__( 'Generate AI Proposals (%d)', 'bulkshift-ai-catalog-for-woocommerce' ),
											selectedIds.length
										)
										: __( 'Generate AI Proposals', 'bulkshift-ai-catalog-for-woocommerce' )
								),
								el(
									Button,
									{
										variant: 'primary',
										__next40pxDefaultSize: true,
										accessibleWhenDisabled: true,
										disabled: ! canApplySelected,
										onClick: function () {
											if ( canApplySelected ) {
												handleApplySelected();
											}
										}
									},
									applicableItems.length
										? sprintf(
											/* translators: %d: Number of modified items to apply. */
											__( 'Approve & Apply Selected (%d)', 'bulkshift-ai-catalog-for-woocommerce' ),
											applicableItems.length
										)
										: __( 'Approve & Apply Selected', 'bulkshift-ai-catalog-for-woocommerce' )
								)
							)
						)
					),
					el(
						CardBody,
						{ size: 'none', className: 'bulkshift-ai-card-body--flush' },
						el(
							'div',
							{ className: 'bulkshift-ai-table-scroll' },
							isLoading
								? el( 'div', { className: 'bulkshift-ai-loading-box' }, el( Spinner, null ) )
								: el(
									'table',
									{ className: 'wp-list-table widefat striped bulkshift-ai-list-table' },
									el(
										'thead',
										null,
										el(
											'tr',
											null,
											el(
												'th',
												{ className: 'bulkshift-ai-col-checkbox' },
												el( CheckboxControl, {
													'aria-label': __( 'Select all items on this page', 'bulkshift-ai-catalog-for-woocommerce' ),
													checked: allSelected,
													__nextHasNoMarginBottom: true,
													onChange: toggleSelectAll
												} )
											),
											el( 'th', { className: 'bulkshift-ai-col-thumb' }, __( 'Preview', 'bulkshift-ai-catalog-for-woocommerce' ) ),
											el( 'th', null, __( 'Item & Context', 'bulkshift-ai-catalog-for-woocommerce' ) ),
											el( 'th', null, __( 'Current Value & Readiness', 'bulkshift-ai-catalog-for-woocommerce' ) ),
											el( 'th', { className: 'bulkshift-ai-col-editor' }, targetType === 'media' ? __( 'Inline Alt Text / AI Diff', 'bulkshift-ai-catalog-for-woocommerce' ) : __( 'AI Proposal Diff', 'bulkshift-ai-catalog-for-woocommerce' ) )
										)
									),
									el(
										'tbody',
										null,
										items.length === 0
											? el(
												'tr',
												{ className: 'no-items' },
												el( 'td', { colSpan: 5 }, __( 'No matching items found for this filter.', 'bulkshift-ai-catalog-for-woocommerce' ) )
											)
											: items.map( function ( item ) {
												var proposalRow = proposalsById[ item.id ];
												var hasValidProposal = !! ( proposalRow && ! proposalRow.error && proposalRow.proposals );
												var inlineEntry = targetType === 'media' ? inlineDrafts[ item.id ] : undefined;
												var isInlineDirty = !! ( inlineEntry && inlineEntry.value !== inlineEntry.original );
												var isDirtyRow = isInlineDirty || hasValidProposal;
												var isChecked = selectedIds.indexOf( item.id ) !== -1;
												var flags = item.status_flags || {};
												var cur = item.current_values || {};
												var inlineValue = inlineEntry !== undefined ? inlineEntry.value : ( cur.alt_text || '' );
												var fileMetaParts = targetType === 'media'
													? [ item.filename, item.dimensions, item.file_size ].filter( Boolean ).join( ' · ' )
													: '';

												return el(
													'tr',
													{
														key: item.id,
														className: isDirtyRow ? 'bulkshift-ai-row--dirty' : undefined
													},
													el(
														'td',
														null,
														el( CheckboxControl, {
															'aria-label': sprintf(
																/* translators: %s: Media or product item title. */
																__( 'Select %s', 'bulkshift-ai-catalog-for-woocommerce' ),
																item.title || ( '#' + item.id )
															),
															checked: isChecked,
															__nextHasNoMarginBottom: true,
															onChange: function ( c ) { toggleItem( item.id, c ); }
														} )
													),
													el(
														'td',
														null,
														item.thumbnail_url
															? el( 'img', { src: item.thumbnail_url, alt: '', className: 'bulkshift-ai-thumb' } )
															: el( 'div', { className: 'bulkshift-ai-thumb' } )
													),
													el(
														'td',
														null,
														el(
															'div',
															null,
															el( 'strong', null, item.title || ( '#' + item.id ) ),
															targetType === 'media' && item.is_unattached
																? el( 'span', { className: 'bulkshift-ai-badge bulkshift-ai-badge--neutral bulkshift-ai-badge--inline' }, __( 'Unattached', 'bulkshift-ai-catalog-for-woocommerce' ) )
																: null
														),
														fileMetaParts
															? el( 'div', { className: 'bulkshift-ai-muted' }, fileMetaParts )
															: null,
														item.parent_context
															? el(
																'div',
																{ className: 'bulkshift-ai-muted' },
																sprintf(
																	/* translators: %s: Parent post title. */
																	__( 'Attached to: %s', 'bulkshift-ai-catalog-for-woocommerce' ),
																	item.parent_context
																)
															)
															: ( targetType === 'media' && item.is_attached
																? el( 'div', { className: 'bulkshift-ai-muted' }, __( 'Used as Featured / Gallery Image', 'bulkshift-ai-catalog-for-woocommerce' ) )
																: null ),
														el(
															'div',
															{ className: 'bulkshift-ai-inline-links' },
															item.edit_url ? el( 'a', { href: item.edit_url, target: '_blank', rel: 'noreferrer' }, __( 'Edit in WP', 'bulkshift-ai-catalog-for-woocommerce' ) ) : null,
															targetType === 'media' && item.humanized_filename
																? el(
																	Button,
																	{
																		variant: 'link',
																		onClick: function () { applyMediaDraftValue( item, item.humanized_filename ); }
																	},
																	__( 'Use filename', 'bulkshift-ai-catalog-for-woocommerce' )
																)
																: null,
															targetType === 'media' && cur.title && cur.title !== item.humanized_filename
																? el(
																	Button,
																	{
																		variant: 'link',
																		onClick: function () { applyMediaDraftValue( item, cur.title ); }
																	},
																	__( 'Use title', 'bulkshift-ai-catalog-for-woocommerce' )
																)
																: null
														)
													),
													el(
														'td',
														null,
														flags.missing_alt ? el( 'span', { className: 'bulkshift-ai-badge bulkshift-ai-badge--warn' }, __( 'Missing Alt', 'bulkshift-ai-catalog-for-woocommerce' ) ) : null,
														flags.weak_alt ? el( 'span', { className: 'bulkshift-ai-badge bulkshift-ai-badge--amber' }, __( 'Weak Alt', 'bulkshift-ai-catalog-for-woocommerce' ) ) : null,
														flags.missing_copy ? el( 'span', { className: 'bulkshift-ai-badge bulkshift-ai-badge--warn' }, __( 'Missing Short Copy', 'bulkshift-ai-catalog-for-woocommerce' ) ) : null,
														flags.ready ? el( 'span', { className: 'bulkshift-ai-badge bulkshift-ai-badge--ok' }, __( 'Ready', 'bulkshift-ai-catalog-for-woocommerce' ) ) : null,
														isDirtyRow ? el( 'span', { className: 'bulkshift-ai-badge bulkshift-ai-badge--info' }, __( 'Modified', 'bulkshift-ai-catalog-for-woocommerce' ) ) : null,
														el(
															'div',
															{ className: 'bulkshift-ai-diff-old' },
															targetType === 'media'
																? ( cur.alt_text || __( '(empty alt text)', 'bulkshift-ai-catalog-for-woocommerce' ) )
																: ( cur.short_description || __( '(empty short description)', 'bulkshift-ai-catalog-for-woocommerce' ) )
														),
														targetType === 'product' && flags.missing_alt
															? el( 'div', { className: 'bulkshift-ai-diff-old' }, __( '(empty featured image alt)', 'bulkshift-ai-catalog-for-woocommerce' ) )
															: null
													),
													el(
														'td',
														null,
														proposalRow && proposalRow.error
															? el(
																Notice,
																{
																	status: 'error',
																	isDismissible: true,
																	onRemove: function () { clearRowProposal( item.id ); }
																},
																proposalRow.error
															)
															: null,
														hasValidProposal
															? el(
																'div',
																{ className: 'bulkshift-ai-diff-box' },
																el(
																	VStack,
																	{ spacing: 2 },
																	( proposalRow.proposals || [] ).map( function ( p ) {
																		return el( TextControl, {
																			key: p.field_key,
																			label: p.label,
																			value: p.new_value,
																			__next40pxDefaultSize: true,
																			__nextHasNoMarginBottom: true,
																			onChange: function ( val ) { updateProposalField( item.id, p.field_key, val ); }
																		} );
																	} ),
																	el(
																		'div',
																		{ className: 'bulkshift-ai-inline-links' },
																		el(
																			Button,
																			{
																				variant: 'link',
																				onClick: function () { clearRowProposal( item.id ); }
																			},
																			__( 'Discard proposal', 'bulkshift-ai-catalog-for-woocommerce' )
																		)
																	)
																)
															)
															: ( targetType === 'media'
																? el(
																	'div',
																	{ className: 'bulkshift-ai-inline-editor' },
																	el( TextControl, {
																		label: sprintf(
																			/* translators: %s: Media attachment title. */
																			__( 'Alt text for %s', 'bulkshift-ai-catalog-for-woocommerce' ),
																			item.title || ( '#' + item.id )
																		),
																		hideLabelFromVision: true,
																		placeholder: __( 'Enter alt text or generate with AI...', 'bulkshift-ai-catalog-for-woocommerce' ),
																		value: inlineValue,
																		__next40pxDefaultSize: true,
																		__nextHasNoMarginBottom: true,
																		onChange: function ( val ) { applyMediaDraftValue( item, val ); }
																	} ),
																	isInlineDirty
																		? el(
																			'div',
																			{ className: 'bulkshift-ai-inline-links' },
																			el(
																				Button,
																				{
																					variant: 'link',
																					onClick: function () { resetMediaDraft( item.id ); }
																				},
																				__( 'Reset', 'bulkshift-ai-catalog-for-woocommerce' )
																			)
																		)
																		: null
																)
																: ( ! proposalRow
																	? el( Text, { variant: 'muted', className: 'bulkshift-ai-muted' }, __( 'Select row and click "Generate AI Proposals"', 'bulkshift-ai-catalog-for-woocommerce' ) )
																	: null ) )
													)
												);
											} )
									)
								)
						)
					),
					el(
						CardFooter,
						{ justify: 'space-between', wrap: true, gap: 2 },
						el(
							Text,
							{ variant: 'muted', className: 'bulkshift-ai-muted' },
							sprintf(
								/* translators: 1: Current page, 2: Total pages, 3: Total items. */
								__( 'Page %1$d / %2$d (%3$d items)', 'bulkshift-ai-catalog-for-woocommerce' ),
								page,
								Math.max( 1, totalPages ),
								totalItems
							)
						),
						el(
							HStack,
							{ spacing: 2, expanded: false, wrap: true },
							el(
								Button,
								{
									variant: 'primary',
									__next40pxDefaultSize: true,
									disabled: ! canApplySelected,
									onClick: handleApplySelected
								},
								applicableItems.length
									? sprintf(
										/* translators: %d: Number of modified items to apply. */
										__( 'Approve & Apply Selected (%d)', 'bulkshift-ai-catalog-for-woocommerce' ),
										applicableItems.length
									)
									: __( 'Approve & Apply Selected', 'bulkshift-ai-catalog-for-woocommerce' )
							),
							el(
								Button,
								{
									variant: 'secondary',
									__next40pxDefaultSize: true,
									disabled: isLoading || page <= 1,
									onClick: function () { setPage( page - 1 ); }
								},
								__( 'Previous', 'bulkshift-ai-catalog-for-woocommerce' )
							),
							el(
								Button,
								{
									variant: 'secondary',
									__next40pxDefaultSize: true,
									disabled: isLoading || page >= Math.max( 1, totalPages ),
									onClick: function () { setPage( page + 1 ); }
								},
								__( 'Next', 'bulkshift-ai-catalog-for-woocommerce' )
							)
						)
					)
				)
			);
		}

		function renderSnapshotsTab() {
			return el(
				Card,
				null,
				el(
					CardBody,
					{ size: 'none', className: 'bulkshift-ai-card-body--flush' },
					el(
						'div',
						{ className: 'bulkshift-ai-table-scroll' },
						el(
							'table',
							{ className: 'wp-list-table widefat striped bulkshift-ai-list-table' },
							el(
								'thead',
								null,
								el(
									'tr',
									null,
									el( 'th', null, __( 'Batch ID', 'bulkshift-ai-catalog-for-woocommerce' ) ),
									el( 'th', null, __( 'Type', 'bulkshift-ai-catalog-for-woocommerce' ) ),
									el( 'th', null, __( 'Items / Fields', 'bulkshift-ai-catalog-for-woocommerce' ) ),
									el( 'th', null, __( 'Model', 'bulkshift-ai-catalog-for-woocommerce' ) ),
									el( 'th', null, __( 'Status', 'bulkshift-ai-catalog-for-woocommerce' ) ),
									el( 'th', null, __( 'Action', 'bulkshift-ai-catalog-for-woocommerce' ) )
								)
							),
							el(
								'tbody',
								null,
								snapshots.length === 0
									? el( 'tr', { className: 'no-items' }, el( 'td', { colSpan: 6 }, __( 'No change batches recorded yet.', 'bulkshift-ai-catalog-for-woocommerce' ) ) )
									: snapshots.map( function ( snap ) {
										var objCount = parseInt( snap.object_count || 0, 10 );
										var fldCount = parseInt( snap.field_count || 0, 10 );
										var itemLabel = sprintf(
											/* translators: %d: Number of modified items in a batch. */
											_n( '%d item', '%d items', objCount, 'bulkshift-ai-catalog-for-woocommerce' ),
											objCount
										);
										var fieldLabel = sprintf(
											/* translators: %d: Number of modified fields in a batch. */
											_n( '%d field', '%d fields', fldCount, 'bulkshift-ai-catalog-for-woocommerce' ),
											fldCount
										);
										var countLabel = sprintf(
											/* translators: 1: Item count label, 2: Field count label. */
											__( '%1$s (%2$s)', 'bulkshift-ai-catalog-for-woocommerce' ),
											itemLabel,
											fieldLabel
										);
										var itemTypeLabel = snap.item_type === 'product'
											? __( 'Product', 'bulkshift-ai-catalog-for-woocommerce' )
											: ( snap.item_type === 'media'
												? __( 'Media', 'bulkshift-ai-catalog-for-woocommerce' )
												: ( snap.item_type === 'mixed' ? __( 'Mixed', 'bulkshift-ai-catalog-for-woocommerce' ) : snap.item_type ) );
										var statusLabel = snap.status === 'applied'
											? __( 'Applied', 'bulkshift-ai-catalog-for-woocommerce' )
											: ( snap.status === 'reverted' ? __( 'Reverted', 'bulkshift-ai-catalog-for-woocommerce' ) : snap.status );

										return el(
											'tr',
											{ key: snap.batch_id },
											el( 'td', null, el( 'code', null, snap.batch_id ) ),
											el( 'td', null, itemTypeLabel ),
											el( 'td', null, countLabel ),
											el( 'td', null, snap.provider_model ),
											el(
												'td',
												null,
												el(
													'span',
													{ className: 'bulkshift-ai-badge ' + ( snap.status === 'applied' ? 'bulkshift-ai-badge--ok' : 'bulkshift-ai-badge--amber' ) },
													statusLabel
												)
											),
											el(
												'td',
												null,
												snap.status === 'applied'
													? el(
														Button,
														{
															variant: 'secondary',
															isDestructive: true,
															__next40pxDefaultSize: true,
															disabled: isWorking,
															onClick: function () { handleRollback( snap.batch_id ); }
														},
														__( 'Undo Batch', 'bulkshift-ai-catalog-for-woocommerce' )
													)
													: el( Text, { variant: 'muted', className: 'bulkshift-ai-muted' }, __( 'Reverted', 'bulkshift-ai-catalog-for-woocommerce' ) )
											)
										);
									} )
							)
						)
					)
				)
			);
		}

		function renderSettingsTab() {
			if ( ! config.canManageSettings ) {
				return el( Notice, { status: 'warning', isDismissible: false }, __( 'Administrator permissions are required to edit global settings.', 'bulkshift-ai-catalog-for-woocommerce' ) );
			}

			return el(
				Card,
				null,
				el(
					CardHeader,
					null,
					el( Heading, { level: 2 }, __( 'AI Generation & Safety Settings', 'bulkshift-ai-catalog-for-woocommerce' ) )
				),
				el(
					CardBody,
					null,
					el(
						'form',
						{ onSubmit: handleSaveSettings },
						el(
							VStack,
							{ spacing: 4 },
							el(
								'div',
								{ className: 'bulkshift-ai-field-constrained' },
								el( TextControl, {
									label: __( 'Maximum Alt Text Length (Characters)', 'bulkshift-ai-catalog-for-woocommerce' ),
									type: 'number',
									min: 40,
									max: 250,
									value: settings.max_alt_length === undefined || settings.max_alt_length === null ? '' : String( settings.max_alt_length ),
									__next40pxDefaultSize: true,
									__nextHasNoMarginBottom: true,
									onChange: function ( v ) {
										if ( v === '' ) {
											setSettings( Object.assign( {}, settings, { max_alt_length: '' } ) );
											return;
										}
										var parsed = parseInt( v, 10 );
										setSettings( Object.assign( {}, settings, { max_alt_length: Number.isNaN( parsed ) ? v : parsed } ) );
									}
								} )
							),
							el(
								'div',
								{ className: 'bulkshift-ai-field-constrained' },
								el( TextControl, {
									label: __( 'Brand Voice & Prompt Tone', 'bulkshift-ai-catalog-for-woocommerce' ),
									value: settings.brand_tone || '',
									__next40pxDefaultSize: true,
									__nextHasNoMarginBottom: true,
									onChange: function ( v ) { setSettings( Object.assign( {}, settings, { brand_tone: v } ) ); }
								} )
							),
							el(
								'div',
								{ className: 'bulkshift-ai-field-constrained' },
								el( TextControl, {
									label: __( 'Output Language Hint (Optional)', 'bulkshift-ai-catalog-for-woocommerce' ),
									help: __( 'Leave blank to follow the site or product language automatically.', 'bulkshift-ai-catalog-for-woocommerce' ),
									value: settings.language_hint || '',
									__next40pxDefaultSize: true,
									__nextHasNoMarginBottom: true,
									onChange: function ( v ) { setSettings( Object.assign( {}, settings, { language_hint: v } ) ); }
								} )
							),
							el(
								'div',
								{ className: 'bulkshift-ai-field-constrained' },
								el( TextControl, {
									label: __( 'Preferred Model Fallback Order (Optional)', 'bulkshift-ai-catalog-for-woocommerce' ),
									help: __( 'Comma-separated model IDs passed to WP AI Client using_model_preference().', 'bulkshift-ai-catalog-for-woocommerce' ),
									value: settings.model_preference || '',
									__next40pxDefaultSize: true,
									__nextHasNoMarginBottom: true,
									onChange: function ( v ) { setSettings( Object.assign( {}, settings, { model_preference: v } ) ); }
								} )
							),
							el( ToggleControl, {
								label: __( 'Detect purely decorative graphics and leave alt text empty', 'bulkshift-ai-catalog-for-woocommerce' ),
								checked: !! settings.skip_decorative,
								__nextHasNoMarginBottom: true,
								onChange: function ( v ) { setSettings( Object.assign( {}, settings, { skip_decorative: v } ) ); }
							} ),
							el( ToggleControl, {
								label: __( 'Remove snapshot history table and settings on plugin uninstall', 'bulkshift-ai-catalog-for-woocommerce' ),
								checked: !! settings.delete_on_uninstall,
								__nextHasNoMarginBottom: true,
								onChange: function ( v ) { setSettings( Object.assign( {}, settings, { delete_on_uninstall: v } ) ); }
							} ),
							el(
								'div',
								{ className: 'bulkshift-ai-form-actions' },
								el(
									Button,
									{
										type: 'submit',
										variant: 'primary',
										__next40pxDefaultSize: true,
										disabled: isWorking
									},
									__( 'Save Settings', 'bulkshift-ai-catalog-for-woocommerce' )
								)
							)
						)
					)
				)
			);
		}

		var mediaTotal = mediaStats.total || 0;
		var mediaMissing = mediaStats.missing_alt || 0;
		var mediaWeak = mediaStats.weak_alt || 0;
		var mediaUnattached = mediaStats.unattached || 0;
		var mediaTotalLabel = sprintf(
			/* translators: %d: Total number of images. */
			_n( '%d image', '%d images', mediaTotal, 'bulkshift-ai-catalog-for-woocommerce' ),
			mediaTotal
		);
		var mediaSummaryText = mediaUnattached > 0
			? sprintf(
				/* translators: 1: Missing alt count, 2: Weak alt count, 3: Unattached count, 4: Total images label. */
				__( '%1$d missing · %2$d weak · %3$d unattached / %4$s', 'bulkshift-ai-catalog-for-woocommerce' ),
				mediaMissing,
				mediaWeak,
				mediaUnattached,
				mediaTotalLabel
			)
			: sprintf(
				/* translators: 1: Missing alt count, 2: Weak alt count, 3: Total images label. */
				__( '%1$d missing · %2$d weak / %3$s', 'bulkshift-ai-catalog-for-woocommerce' ),
				mediaMissing,
				mediaWeak,
				mediaTotalLabel
			);

		var wooTotal = wooStats.total || 0;
		var wooMissingCopy = wooStats.missing_short_desc || 0;
		var wooTotalLabel = sprintf(
			/* translators: %d: Total number of WooCommerce products. */
			_n( '%d product', '%d products', wooTotal, 'bulkshift-ai-catalog-for-woocommerce' ),
			wooTotal
		);
		var wooSummaryText = wooStats.active
			? sprintf(
				/* translators: 1: Count of products missing short descriptions, 2: Total products label. */
				__( '%1$d missing copy · %2$s', 'bulkshift-ai-catalog-for-woocommerce' ),
				wooMissingCopy,
				wooTotalLabel
			)
			: __( 'Activate WooCommerce to audit products', 'bulkshift-ai-catalog-for-woocommerce' );

		var connectorStatusLabel = wp.hooks.applyFilters(
			'bulkshift_ai_connector_status_label',
			environment.configured_count > 0
				? __( 'Ready for Interactive Previews', 'bulkshift-ai-catalog-for-woocommerce' )
				: __( 'Configure in Settings > Connectors', 'bulkshift-ai-catalog-for-woocommerce' ),
			{ environment: environment }
		);

		var tabPanelContext = {
			environment: environment,
			summary: summary,
			setNotice: setNotice,
			onRefresh: function () {
				loadAudit( targetType, filter, activeSearch, page );
				loadSnapshots();
				refreshStatus();
			}
		};

		return el(
			VStack,
			{ spacing: 5 },
			el(
				Card,
				{ className: 'bulkshift-ai-header-card' },
				el(
					CardBody,
					null,
					el(
						Flex,
						{ wrap: true, gap: 4, align: 'center', justify: 'space-between' },
						el(
							FlexBlock,
							null,
							el(
								VStack,
								{ spacing: 1 },
								el( Heading, { level: 1 }, __( 'BulkShift AI Catalog for WooCommerce', 'bulkshift-ai-catalog-for-woocommerce' ) ),
								el( Text, { as: 'p', variant: 'muted', className: 'bulkshift-ai-muted' }, __( 'Zero-markup BYOK AI enrichment using WordPress Connectors with diff review and 1-click rollback.', 'bulkshift-ai-catalog-for-woocommerce' ) )
							)
						),
						config.canManageSettings
							? el(
								FlexItem,
								null,
								el(
									Button,
									{
										variant: environment.is_ready ? 'secondary' : 'primary',
										__next40pxDefaultSize: true,
										href: environment.connectors_url || 'options-connectors.php'
									},
									environment.is_ready
										? __( 'Manage AI Connectors', 'bulkshift-ai-catalog-for-woocommerce' )
										: __( 'Configure AI Provider in Connectors', 'bulkshift-ai-catalog-for-woocommerce' )
								)
							)
							: null
					)
				)
			),
			! environment.is_ready
				? el(
					Notice,
					{ status: 'warning', isDismissible: false },
					config.canManageSettings
						? __( 'No AI Connector with text/vision support is currently configured. Visit Settings > Connectors to connect OpenAI, Anthropic, Google, or a local connector (zero plugin markup). Auditing still works offline.', 'bulkshift-ai-catalog-for-woocommerce' )
						: __( 'No AI Connector with text/vision support is currently configured. Ask a site administrator to configure an AI provider under Settings > Connectors. Auditing still works offline.', 'bulkshift-ai-catalog-for-woocommerce' )
				)
				: null,
			notice
				? el(
					Notice,
					{
						status: notice.status,
						onRemove: function () { setNotice( null ); }
					},
					notice.text
				)
				: null,
			el(
				Grid,
				{
					className: 'bulkshift-ai-kpi-grid',
					gap: 4,
					templateColumns: 'repeat(auto-fit, minmax(min(200px, 100%), 1fr))'
				},
				el(
					Card,
					{ className: 'bulkshift-ai-kpi-card' },
					el(
						CardBody,
						null,
						el(
							VStack,
							{ spacing: 1 },
							el( Text, { className: 'bulkshift-ai-kpi-label' }, __( 'WooCommerce Catalog Readiness', 'bulkshift-ai-catalog-for-woocommerce' ) ),
							el(
								Heading,
								{ level: 2, className: 'bulkshift-ai-kpi-value' },
								wooStats.active
									? sprintf(
										/* translators: %d: WooCommerce catalog readiness percentage score. */
										__( '%d%%', 'bulkshift-ai-catalog-for-woocommerce' ),
										wooStats.readiness_score !== undefined ? wooStats.readiness_score : 100
									)
									: __( 'N/A', 'bulkshift-ai-catalog-for-woocommerce' )
							),
							el( Text, { variant: 'muted', className: 'bulkshift-ai-muted' }, wooSummaryText )
						)
					)
				),
				el(
					Card,
					{ className: 'bulkshift-ai-kpi-card' },
					el(
						CardBody,
						null,
						el(
							VStack,
							{ spacing: 1 },
							el( Text, { className: 'bulkshift-ai-kpi-label' }, __( 'Media Alt Readiness', 'bulkshift-ai-catalog-for-woocommerce' ) ),
							el(
								Heading,
								{ level: 2, className: 'bulkshift-ai-kpi-value' },
								sprintf(
									/* translators: %d: Media alt text readiness percentage score. */
									__( '%d%%', 'bulkshift-ai-catalog-for-woocommerce' ),
									mediaStats.readiness_score !== undefined ? mediaStats.readiness_score : 100
								)
							),
							el( Text, { variant: 'muted', className: 'bulkshift-ai-muted' }, mediaSummaryText )
						)
					)
				),
				el(
					Card,
					{ className: 'bulkshift-ai-kpi-card' },
					el(
						CardBody,
						null,
						el(
							VStack,
							{ spacing: 1 },
							el( Text, { className: 'bulkshift-ai-kpi-label' }, __( 'WP AI Client Connectors', 'bulkshift-ai-catalog-for-woocommerce' ) ),
							el(
								Heading,
								{ level: 2, className: 'bulkshift-ai-kpi-value' },
								sprintf(
									/* translators: %d: Number of configured AI connectors. */
									__( '%d Configured', 'bulkshift-ai-catalog-for-woocommerce' ),
									environment.configured_count || 0
								)
							),
							el( Text, { variant: 'muted', className: 'bulkshift-ai-muted' }, connectorStatusLabel )
						)
					)
				)
			),
			el(
				TabPanel,
				{
					className: 'bulkshift-ai-tabs',
					initialTabName: initialTab,
					onSelect: function ( tabName ) {
						syncTabToUrl( tabName, allowedTabSlugs );
						if ( tabName === 'snapshots' && activeTabRef.current !== 'snapshots' ) {
							loadSnapshots();
						}
						activeTabRef.current = tabName;
					},
					tabs: tabs
				},
				function ( tab ) {
					var customNode = wp.hooks.applyFilters( 'bulkshift_ai_render_tab', null, tab, tabPanelContext );
					if ( customNode ) {
						return customNode;
					}
					if ( tab.name === 'autopilot' ) {
						return wp.hooks.applyFilters( 'bulkshift_ai_autopilot_panel', null, tabPanelContext );
					}
					if ( tab.name === 'snapshots' ) {
						return renderSnapshotsTab();
					}
					if ( tab.name === 'settings' ) {
						return renderSettingsTab();
					}
					return renderAuditTab();
				}
			)
		);
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		var container = document.getElementById( 'bulkshift-ai-admin-root' );
		if ( ! container ) {
			return;
		}
		if ( wp.element.createRoot ) {
			wp.element.createRoot( container ).render( el( App, null ) );
		} else {
			wp.element.render( el( App, null ), container );
		}
	} );
}( window.wp ) );

const {
	Card,
	CardHeader,
	CardBody,
	CardFooter,
	__experimentalHeading: Heading,
	Button,
	TextControl,
	ToggleControl,
	SelectControl,
	RangeControl,
	FlexBlock,
	Flex,
	Modal,
	Notice,
	Dashicon,
	CheckboxControl
} = wp.components;

const {
	render,
	Component,
	Fragment
} = wp.element;

/**
 * Adapter matrix (ADMIN-001). One row per registered adapter, in registry order.
 * Long texts (probe reason, setup steps) open in a modal behind an (i) trigger.
 */
class AdapterMatrix extends Component {

	constructor( props ) {

		super( props );

		this.state = {
			snapshot: props.snapshot,
			enabling: false,
			error: '',
			modal: null,
			recovery: null,
		};

		this.stepTimer = null;

	}

	componentDidMount() {
		// Reloading the page during a rebuild resumes the pending switch (ADMIN-001).
		if ( this.state.snapshot && this.state.snapshot.pending ) {
			this.scheduleStep( 0 );
		}
	}

	componentWillUnmount() {
		clearTimeout( this.stepTimer );
	}

	scheduleStep( delay ) {
		clearTimeout( this.stepTimer );
		this.stepTimer = setTimeout( () => this.step(), delay );
	}

	/**
	 * Advance the pending switch in bounded server requests until it finishes or fails.
	 */
	step() {

		this.request( { dispatch: 'vector_index.dispatch_switch_step' } ).then( ( response ) => {

			const data = response.data || {};

			if ( ! response.success ) {
				this.setState( { error: this.errorMessage( data, 'The switch could not be resumed.' ) } );
				this.refreshSnapshot();
				return;
			}

			this.applySnapshot( data.vector_index );

		} ).catch( () => {
			// Network hiccup: the job keeps its checkpoint, so try again shortly.
			this.scheduleStep( 5000 );
		} );

	}

	applySnapshot( snapshot ) {

		if ( ! snapshot ) {
			return;
		}

		this.setState( { snapshot: snapshot } );

		if ( snapshot.pending ) {
			this.scheduleStep( 1000 );
		}

	}

	request( data ) {
		return wp.apiFetch( {
			method: 'POST',
			url: this.props.ajaxURL,
			data: data,
		} );
	}

	errorMessage( data, fallback ) {
		if ( data && 'object' === typeof data && data.message ) {
			return String( data.message );
		}
		if ( 'string' === typeof data && data ) {
			return data;
		}
		return fallback;
	}

	refreshSnapshot() {
		return this.request( { dispatch: 'vector_index.dispatch_snapshot' } ).then( ( response ) => {
			if ( response.success && response.data && response.data.vector_index ) {
				this.applySnapshot( response.data.vector_index );
			}
		} ).catch( () => {} );
	}

	enable( adapter, recovery ) {

		this.setState( { enabling: adapter.id, error: '' } );

		const data = {
			dispatch: 'vector_index.dispatch_enable',
			id: adapter.id,
		};

		if ( recovery ) {
			data.recovery = recovery;
		}

		this.request( data ).then( ( response ) => {

			const data = response.data || {};

			if ( response.success ) {
				this.setState( { enabling: false } );
				this.applySnapshot( data.vector_index );
				return;
			}

			if ( data.requires_recovery ) {
				// The source index can't be read: ask for a confirmed rebuild scope (STORE-001).
				this.setState( {
					enabling: false,
					recovery: {
						id: adapter.id,
						message: this.errorMessage( data, '' ),
						selected: [],
					},
				} );
				if ( data.vector_index ) {
					this.setState( { snapshot: data.vector_index } );
				}
				return;
			}

			this.setState( {
				enabling: false,
				error: this.errorMessage( data, 'The adapter could not be enabled.' ),
			} );

			if ( data.vector_index ) {
				this.setState( { snapshot: data.vector_index } );
			} else {
				this.refreshSnapshot();
			}

		} ).catch( ( error ) => {
			this.setState( {
				enabling: false,
				error: ( error && error.message ) ? error.message : 'The adapter could not be enabled.',
			} );
			this.refreshSnapshot();
		} );

	}

	adapterName( id ) {
		const adapter = ( this.state.snapshot.adapters || [] ).find( ( item ) => item.id === id );
		return adapter ? adapter.name : id;
	}

	infoButton( label, modal ) {
		return <Button
			icon="info-outline"
			label={ label }
			showTooltip={ true }
			isSmall={ true }
			className="jet-ai-search-matrix__info"
			onClick={ () => this.setState( { modal: modal } ) }
		/>;
	}

	renderModal() {

		const modal = this.state.modal;

		if ( ! modal ) {
			return null;
		}

		return <Modal
			title={ modal.title }
			onRequestClose={ () => this.setState( { modal: null } ) }
			className="jet-ai-search-matrix__modal"
		>
			{ modal.steps && <ol className="jet-ai-search-matrix__steps">
				{ modal.steps.map( ( step, index ) => <li key={ index }>{ step }</li> ) }
			</ol> }
			{ modal.text && <p className="jet-ai-search-matrix__text">{ modal.text }</p> }
		</Modal>;

	}

	toggleRecoveryType( postType ) {

		const recovery = this.state.recovery;
		const selected = recovery.selected.includes( postType )
			? recovery.selected.filter( ( item ) => item !== postType )
			: [ ...recovery.selected, postType ];

		this.setState( { recovery: { ...recovery, selected: selected } } );

	}

	renderRecoveryModal() {

		const recovery = this.state.recovery;

		if ( ! recovery ) {
			return null;
		}

		const postTypes = this.props.postTypes || [];
		const labels    = postTypes
			.filter( ( postType ) => recovery.selected.includes( postType.value ) )
			.map( ( postType ) => postType.label );

		return <Modal
			title={ 'Rebuild ' + this.adapterName( recovery.id ) + ' from WordPress posts' }
			onRequestClose={ () => this.setState( { recovery: null } ) }
			className="jet-ai-search-matrix__modal"
		>
			{ recovery.message && <p className="jet-ai-search-matrix__text">{ recovery.message }</p> }
			<p className="jet-ai-search-matrix__text">
				The new index will be built from the current published, non-password-protected posts of the selected types.
				This generates fresh embeddings through the Open AI API, so it uses API credits, and the new index can contain different posts than the current one.
				The current adapter stays enabled until the new index is ready.
			</p>
			<div className="jet-ai-search-matrix__scope">
				{ postTypes.map( ( postType ) => <CheckboxControl
					key={ postType.value }
					label={ postType.label }
					checked={ recovery.selected.includes( postType.value ) }
					onChange={ () => this.toggleRecoveryType( postType.value ) }
				/> ) }
			</div>
			{ labels.length > 0 && <p className="jet-ai-search-matrix__text">
				Scope: { labels.join( ', ' ) }.
			</p> }
			<Flex justify="flex-end">
				<Button
					variant="tertiary"
					onClick={ () => this.setState( { recovery: null } ) }
				>Cancel</Button>
				<Button
					variant="primary"
					disabled={ ! recovery.selected.length }
					onClick={ () => {
						const adapter = ( this.state.snapshot.adapters || [] ).find( ( item ) => item.id === recovery.id );
						this.setState( { recovery: null } );
						if ( adapter ) {
							this.enable( adapter, recovery.selected );
						}
					} }
				>Rebuild and enable</Button>
			</Flex>
		</Modal>;

	}

	renderRow( adapter, activeId, pending ) {

		const isEnabled = adapter.id === activeId;
		const steps     = Array.isArray( adapter.setup_instructions ) ? adapter.setup_instructions : [];
		const canEnable = adapter.supported && ! isEnabled && ! pending && ! this.state.enabling;
		const isBusy    = this.state.enabling === adapter.id || ( pending && pending.id === adapter.id );

		return <tr key={ adapter.id }>
			<td>
				<strong>{ adapter.name }</strong>
				{ adapter.description && <div className="jet-ai-search-matrix__desc">{ adapter.description }</div> }
			</td>
			<td>
				{ adapter.supported ? 'Yes' : <span className="jet-ai-search-matrix__inline">
					No
					{ this.infoButton( 'Why is ' + adapter.name + ' not supported?', {
						title: adapter.name + ': not supported',
						text: adapter.reason || 'The environment check did not report a reason.',
					} ) }
				</span> }
			</td>
			<td>
				{ isEnabled ? <span className="jet-ai-search-matrix__inline">
					Yes
					{ ! adapter.supported && <span
						role="img"
						aria-label="Enabled adapter is unsupported"
						title="Enabled adapter is unsupported"
						className="jet-ai-search-matrix__warning"
					><Dashicon icon="warning" /></span> }
				</span> : 'No' }
			</td>
			<td>
				{ steps.length ? <span className="jet-ai-search-matrix__inline">
					{ steps.length } { 1 === steps.length ? 'step' : 'steps' }
					{ this.infoButton( 'Setup instructions for ' + adapter.name, {
						title: 'How to set up ' + adapter.name,
						steps: steps,
					} ) }
				</span> : '—' }
			</td>
			<td>
				<Button
					variant="secondary"
					disabled={ ! canEnable }
					isBusy={ isBusy }
					onClick={ () => this.enable( adapter ) }
				>{ isEnabled ? 'Enabled' : ( isBusy ? 'Enabling...' : 'Enable' ) }</Button>
			</td>
		</tr>;

	}

	render() {

		const snapshot  = this.state.snapshot || {};
		const adapters  = Array.isArray( snapshot.adapters ) ? snapshot.adapters : [];
		const pending   = snapshot.pending || null;
		const lastError = snapshot.last_switch_error || null;

		return <Card style={ { margin: "0 0 20px" } }>
			<CardHeader>
				<Heading level={ 3 }>Vector Index</Heading>
			</CardHeader>
			<CardBody>
				{ pending && <Notice status="info" isDismissible={ false }>
					Switching to { this.adapterName( pending.id ) }: { pending.status }
				</Notice> }
				{ lastError && ! pending && <Notice status="error" isDismissible={ false }>
					Switching to { this.adapterName( lastError.id ) } failed: { lastError.message }
				</Notice> }
				{ this.state.error && <Notice
					status="error"
					onRemove={ () => this.setState( { error: '' } ) }
				>{ this.state.error }</Notice> }
				<table className="widefat striped jet-ai-search-matrix">
					<thead>
						<tr>
							<th scope="col">Name</th>
							<th scope="col">Is supported</th>
							<th scope="col">Is enabled</th>
							<th scope="col">Instructions how to setup</th>
							<th scope="col">Enable</th>
						</tr>
					</thead>
					<tbody>
						{ adapters.map( ( adapter ) => this.renderRow( adapter, snapshot.active_id, pending ) ) }
					</tbody>
				</table>
			</CardBody>
			{ this.renderModal() }
			{ this.renderRecoveryModal() }
		</Card>;

	}

}

const adminStyles = `
.jet-ai-search-matrix th, .jet-ai-search-matrix td { vertical-align: middle; }
.jet-ai-search-matrix th:nth-child(1) { width: 40%; }
.jet-ai-search-matrix__desc { color: #646970; margin-top: 4px; }
.jet-ai-search-matrix__inline { display: inline-flex; align-items: center; gap: 2px; white-space: nowrap; }
.jet-ai-search-matrix__info.components-button.has-icon { min-width: 24px; width: 24px; height: 24px; padding: 0; color: #2271b1; }
.jet-ai-search-matrix__warning { color: #d63638; display: inline-flex; margin-left: 4px; }
.jet-ai-search-matrix__modal { max-width: 640px; }
.jet-ai-search-matrix__steps { margin: 0 0 0 1.4em; }
.jet-ai-search-matrix__steps li { margin-bottom: 10px; line-height: 1.5; }
.jet-ai-search-matrix__text { margin: 0 0 12px; line-height: 1.5; white-space: pre-line; }
.jet-ai-search-matrix__scope { margin: 0 0 12px; }
.jet-ai-search-matrix__scope > * + * { margin-top: 8px; }

/* Own spacing: recent wp-components no longer add gaps between controls. */
.jet-ai-search .components-card__header h3 { margin: 0; }
.jet-ai-search .components-card__body > * + * { margin-top: 16px; }
.jet-ai-search .components-card__body > div > .components-base-control + .components-base-control { margin-top: 16px; }
.jet-ai-search .components-base-control,
.jet-ai-search .components-base-control__field { margin-bottom: 0; }
.jet-ai-search .components-base-control__label,
.jet-ai-search .components-input-control__label { display: inline-block; margin-bottom: 8px; }
.jet-ai-search .components-toggle-control .components-base-control__field label,
.jet-ai-search .components-checkbox-control label { margin-bottom: 0; }
.jet-ai-search .components-base-control__help { margin-top: 8px; margin-bottom: 0; }
.jet-ai-search .components-card__footer { gap: 12px; flex-wrap: wrap; }
.jet-ai-search .components-notice { margin: 0 0 16px; }
.jet-ai-search .components-notice + table { margin-top: 0; }
.jet-ai-search-matrix__modal .components-base-control,
.jet-ai-search-matrix__modal .components-base-control__field { margin-bottom: 0; }
.jet-ai-search-matrix__modal .components-flex { gap: 8px; margin-top: 16px; }
`;

class App extends Component {

	constructor( props ) {

		super( props );
		this.state = { fetch_post_type: 'post', done: 0, total: 0, ...this.props.data };

	}

	ajaxURL() {
		return window.ajaxurl + '?action=jet_ai_search_dispatch&nonce=' + window.JetAISearchData.nonce;
	}

	saveOptions() {
		this.setState( { saving: true } );
		wp.apiFetch( {
			method: 'POST',
			url: this.ajaxURL(),
			data: {
				dispatch: 'settings.dispatch_update',
				settings: {
					api_key: this.state.api_key,
					mode: this.state.mode,
					strictness: this.state.strictness,
					limit: this.state.limit,
					auto_fetch: this.state.auto_fetch,
				},
			}
		} ).then( ( response ) => {

			this.setState( { saving: false } );

			if ( ! response.success ) {
				alert( response.data );
			}

		} ).catch( ( error ) => {
			this.setState( { saving: false } );
			alert( error );
		} );
	}

	clearData() {
		wp.apiFetch( {
			method: 'POST',
			url: this.ajaxURL(),
			data: {
				dispatch: 'data.dispatch_clear',
				nonce: window.JetAISearchData.nonce,
			}
		} ).then( ( response ) => {
			
			if ( ! response.success ) {
				alert( response.data );
				return;
			}

			window.location.reload();
		} );
	}

	fetchChunk( chunk ) {
		wp.apiFetch( {
			method: 'POST',
			url: this.ajaxURL(),
			data: {
				dispatch: 'data.dispatch_fetch',
				nonce: window.JetAISearchData.nonce,
				post_type: this.state.fetch_post_type,
				api_key: this.state.api_key,
				chunk: chunk,
			}
		} ).then( ( response ) => {

			if ( ! response.success ) {
				this.setState( { fetching: false } );
				alert( response.data );
				return;
			}

			this.setState( { 
				done: response.data.done,
				total: response.data.total 
			} );

			if ( response.data.has_next ) {
				this.fetchChunk( chunk + 1 );
			} else {
				this.setState( { fetching: false } );
				this.setState( { 
					done: 0,
					total: 0 
				} );
			}
		} ).catch( ( error ) => {
			this.setState( { fetching: false } );
		} );
	}

	fetchContent() {
		this.setState( { fetching: true } );
		this.fetchChunk( 1 );
	}

	fetchButtonLabel() {
		if ( this.state.fetching ) {
			return 'Fetching...';
		} else {
			return 'Fetch';
		}
	}

	saveButtonLabel() {
		if ( this.state.saving ) {
			return 'Updating...';
		} else {
			return 'Update Settings';
		}
	}

	isAutoFetchEnabled( postType ) {
		return this.state.auto_fetch.length && this.state.auto_fetch.includes( postType );
	}

	swithAutoFetch( postType ) {
		
		postType = postType || false;
		const newAutoFetch = [ ...this.state.auto_fetch ];
		const postTypes = [];

		if ( postType ) {
			postTypes.push( postType );
		} else {
			for ( var i = 0; i < this.props.postTypes.length; i++ ) {
				postTypes.push( this.props.postTypes[ i ].value );
			}
		}

		for( var i = 0, length1 = postTypes.length; i < length1; i++ ) {
			if ( this.isAutoFetchEnabled( postTypes[i] ) ) {
				newAutoFetch.splice( newAutoFetch.indexOf( postTypes[i] ), 1 );
			} else {
				newAutoFetch.push( postTypes[i] );
			}
		}

		this.setState( { auto_fetch: newAutoFetch } );

	}

	modeDesc() {
		switch ( this.state.mode ) {
			case 'all':
				return 'All queries with `s` parameter will work in AI mode';
			case 'by_request':
				return 'Query will work in AI mode only if `is_ai` parameter presented in Request. You need to add this paramter on your side.';
			case 'none':
				return 'Only AJAX search by JetSearch will work in AI mode (if used on this website)';
		}
	}

	render() {

		return ( <div
			className="jet-ai-search"
			style={ { padding: "20px 20px 20px 0" } }
		>
			<Card 
				style={ { margin: "0 0 20px" } }
			>
				<CardHeader>
					<Heading level={ 3 }>Settings</Heading>
				</CardHeader>
				<CardBody>
					<TextControl
						label="Open AI API key"
						value={ this.state.api_key }
						help="Find details at Open AI documentation - https://openai.com/product#made-for-developers"
						onChange={ ( value ) => {
							this.setState( { api_key: value } );
						} }
					/>
					<SelectControl
						label="Working Mode"
						value={ this.state.mode }
						help={ this.modeDesc() }
						onChange={ ( value ) => {
							this.setState( { mode: value } );
						} }
						options={[
							{
								label: 'All',
								value: 'all'
							},
							{
								label: 'By request',
								value: 'by_request'
							},
							{
								label: 'None',
								value: 'none'
							}
						]}
					/>
					<RangeControl
						label="Strictness"
						help="0 - is most 'strict' results, 1 - most 'gentle'. For lower values there are more chances AI search will returns empty results."
						max={ 1 }
						min={ 0 }
						step={ 0.01 }
						value={ this.state.strictness }
						onChange={ ( value ) => {
							this.setState( { strictness: value } );
						} }
					/>
					<TextControl
						label="Results Limit"
						help="Max number of results AI search will return. This option is not related to `posts per page` option of the query where AI search will be applied."
						max={ 100 }
						min={ 1 }
						type="number"
						step={ 1 }
						value={ this.state.limit }
						onChange={ ( value ) => {
							this.setState( { limit: parseInt( value, 10 ) } );
						} }
					/>
				</CardBody>
				<CardFooter>
					<Button
						variant="primary"
						onClick={ () => { this.saveOptions() } }
						disabled={ this.state.saving }
					>{ this.saveButtonLabel() }</Button>
				</CardFooter>
			</Card>
			<style>{ adminStyles }</style>
			<AdapterMatrix
				snapshot={ this.props.vectorIndex }
				ajaxURL={ this.ajaxURL() }
				postTypes={ this.props.postTypes }
			/>
			<Flex
				gap="20px"
				align="stretch"
			>
				<FlexBlock>
					<Card>
						<CardHeader>
							<Heading level={ 3 }>Fetched Content Statistics</Heading>
						</CardHeader>
						<CardBody>
							{ ! this.props.stats.length && <div>
								You not fetched any content yet.
							</div> }
							{ this.props.stats.length && <ul style={ { margin: 0 } }>
								{ this.props.stats.map( ( item ) => {
									return <li style={ { padding: '3px 0' } }>
										{ item.label } - { null === item.fetched ? 'Unavailable' : item.fetched }/{ item.total }
									</li> 
								} ) }
							</ul> }
							{ this.props.statsError && <p style={ { margin: '8px 0 0', color: '#646970' } }>
								{ this.props.statsError }
							</p> }
						</CardBody>
						<CardFooter>
							<Button
								variant="secondary"
								isDestructive={ true }
								onClick={ () => {
									if ( confirm( 'Are you sure?' ) ) {
										this.clearData();
									}
								} }
							>Clear Fetched Content</Button>
						</CardFooter>
					</Card>
				</FlexBlock>
				<FlexBlock>
					<Card>
						<CardHeader>
							<Heading level={ 3 }>Auto-Fetch</Heading>
						</CardHeader>
						<CardBody>
							{ this.props.postTypes.map( ( postType ) => {
								return <ToggleControl
									checked={ this.isAutoFetchEnabled( postType.value ) }
									label={ postType.label }
									onChange={ () => this.swithAutoFetch( postType.value ) }
								/>
							} ) }
						</CardBody>
						<CardFooter>
							<Button
								variant="primary"
								onClick={ () => { this.saveOptions() } }
								disabled={ this.state.saving }
							>{ this.saveButtonLabel() }</Button>
						</CardFooter>
					</Card>
				</FlexBlock>
				<FlexBlock>
					<Card>
						<CardHeader>
							<Heading level={ 3 }>Fetch Content</Heading>
						</CardHeader>
						<CardBody>
							{ ! this.state.api_key && <div>
								Please set your Open AI API Key to fetch the content.
							</div> }
							{ this.state.api_key && <div>
								<SelectControl
									label="Select Post Type to fetch data from"
									options={ this.props.postTypes }
									value={ this.state.fetch_post_type }
									onChange={ ( value ) => {
										this.setState( { fetch_post_type: value } );
									} }
									help="Already fetched posts will be rewritten with new"
								/>
							</div> }
						</CardBody>
						<CardFooter>
							<Button
								variant="primary"
								disabled={ ! this.state.api_key || this.state.fetching }
								onClick={ () => { this.fetchContent(); } }
							>{ this.fetchButtonLabel() }</Button>
							{ this.state.fetching && <div>
								{ this.state.done } / { this.state.total }
							</div> }
						</CardFooter>
					</Card>
				</FlexBlock>
			</Flex>
		</div> );
	}

}

const controlEl = document.getElementById( 'jet_ai_search_app' );

if ( controlEl ) {
	render(
		<App
			data={ window.JetAISearchData.settings }
			stats={ window.JetAISearchData.stats }
			postTypes={ window.JetAISearchData.post_types }
			statsError={ window.JetAISearchData.stats_error }
			vectorIndex={ window.JetAISearchData.vector_index }
		/>,
		controlEl
	);
}

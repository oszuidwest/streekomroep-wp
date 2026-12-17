// Editor side of the Desking blocks (lib/desking.php). Built with esbuild against the wp.* globals.
const { InspectorControls, useBlockProps } = wp.blockEditor;
const { getBlockType, registerBlockType } = wp.blocks;
const { PanelBody, RangeControl, SelectControl, TextControl, ToggleControl } =
	wp.components;
const { useEntityRecords } = wp.coreData;
const { decodeEntities } = wp.htmlEntities;

const times = ( count, render ) =>
	Array.from( { length: count }, ( _, i ) => render( i ) );

const Box = ( { className = '' } ) => (
	<span className={ `zw-sketch__box ${ className }` } />
);

const Lines = ( { count = 2 } ) =>
	times( count, ( i ) => (
		<span
			key={ i }
			className={ `zw-sketch__line${
				i === count - 1 ? ' zw-sketch__line--short' : ''
			}` }
		/>
	) );

const Tile = ( { lines, className = '' } ) => (
	<div className={ className }>
		<Box />
		<div>
			<Lines count={ lines } />
		</div>
	</div>
);

// A grey sketch of each block's layout on the site, per breakpoint (see sketch.css).
const SKETCHES = {
	'streekomroep/top-stories': () => (
		<div className="zw-sketch__top">
			{ times( 3, ( i ) => (
				<Box key={ i } />
			) ) }
		</div>
	),
	'streekomroep/nu-op-fmtv': () => (
		<div className="zw-sketch__grid zw-sketch__fm-tv">
			<Box className="zw-sketch__fm" />
			<Box className="zw-sketch__tv" />
		</div>
	),
	'streekomroep/artikel-lijst': ( { count } ) => (
		<div className="zw-sketch__grid zw-sketch__articles">
			{ times( count, ( i ) => (
				<Tile key={ i } lines={ 3 } className="zw-sketch__tile" />
			) ) }
		</div>
	),
	'streekomroep/tv-gemist': ( { count } ) => (
		<div className="zw-sketch__band">
			<div className="zw-sketch__grid zw-sketch__videos">
				{ times( count, ( i ) => (
					<Tile key={ i } lines={ 2 } className="zw-sketch__video" />
				) ) }
			</div>
			<div className="zw-sketch__chips">
				{ times( 5, ( i ) => (
					<Box key={ i } />
				) ) }
			</div>
		</div>
	),
	'streekomroep/dossiers-carrousel': () => (
		<div className="zw-sketch__row zw-sketch__dossiers">
			{ times( 6, ( i ) => (
				<Box key={ i } />
			) ) }
		</div>
	),
	'streekomroep/fragmenten-carrousel': () => (
		<div className="zw-sketch__band">
			<Tile
				lines={ 3 }
				className="zw-sketch__grid zw-sketch__fragment"
			/>
			<div className="zw-sketch__row zw-sketch__fragments">
				{ times( 4, ( i ) => (
					<Tile key={ i } lines={ 1 } className="zw-sketch__fragment" />
				) ) }
			</div>
		</div>
	),
	'streekomroep/dossier': ( { count } ) => (
		<div className="zw-sketch__band">
			<div className="zw-sketch__dossier">
				<Box />
				<div>
					<Lines />
					{ times( count, ( i ) => (
						<span key={ i } className="zw-sketch__line" />
					) ) }
				</div>
			</div>
		</div>
	),
};

function summary( attributes, dossierOptions ) {
	const { heading, dossier, count, offset, dedupe } = attributes;
	const parts = [];

	if ( heading ) {
		parts.push( `“${ heading }”` );
	}
	if ( dossier !== undefined ) {
		parts.push(
			dossierOptions.find( ( option ) => option.value === dossier )?.label ??
				'geen dossier gekozen'
		);
	}
	if ( count !== undefined ) {
		parts.push(
			`${ count } ${ dedupe === undefined ? 'artikelen' : "video's" }`
		);
	}
	if ( offset ) {
		parts.push( `vanaf het ${ offset + 1 }e` );
	}
	if ( dedupe !== undefined ) {
		parts.push( dedupe ? 'één per programma' : 'alle uitzendingen' );
	}

	return parts.join( ', ' );
}

// One edit for every Desking block: a control for each attribute the block has, and a sketch instead of a preview.
function Edit( { name, attributes, setAttributes } ) {
	const { heading, dossier, count, offset, dedupe } = attributes;
	const dossiers =
		useEntityRecords(
			'taxonomy',
			'dossier',
			{ per_page: -1, orderby: 'name', _fields: 'id,name' },
			{ enabled: dossier !== undefined }
		).records ?? [];
	const dossierOptions = dossiers.map( ( { id, name } ) => ( {
		value: id,
		label: decodeEntities( name ),
	} ) );
	const { title, attributes: schema } = getBlockType( name );
	const Sketch = SKETCHES[ name ];
	const set = ( key ) => ( value ) => setAttributes( { [ key ]: value } );
	const hasSettings = [ heading, dossier, count, offset, dedupe ].some(
		( value ) => value !== undefined
	);

	return (
		<>
			{ hasSettings && (
				<InspectorControls>
					<PanelBody title="Instellingen">
						{ heading !== undefined && (
							<TextControl
								__next40pxDefaultSize
								label="Kop"
								help={
									dossier !== undefined
										? 'Leeg laat de naam van het dossier zien.'
										: 'Leeg laat geen kop zien.'
								}
								value={ heading }
								onChange={ set( 'heading' ) }
							/>
						) }
						{ dossier !== undefined && (
							<SelectControl
								__next40pxDefaultSize
								label="Dossier"
								value={ dossier }
								options={ [
									{ value: 0, label: 'Kies een dossier' },
									...dossierOptions,
								] }
								onChange={ ( id ) =>
									setAttributes( { dossier: Number( id ) } )
								}
							/>
						) }
						{ count !== undefined && (
							<RangeControl
								__next40pxDefaultSize
								label="Aantal"
								min={ schema.count.minimum }
								max={ schema.count.maximum }
								value={ count }
								onChange={ set( 'count' ) }
							/>
						) }
						{ offset !== undefined && (
							<RangeControl
								__next40pxDefaultSize
								label="Sla over"
								help="Zoveel nieuwste artikelen overslaan, bijvoorbeeld omdat een blok erboven ze al laat zien."
								min={ schema.offset.minimum }
								max={ schema.offset.maximum }
								value={ offset }
								onChange={ set( 'offset' ) }
							/>
						) }
						{ dedupe !== undefined && (
							<ToggleControl
								label="Eén uitzending per programma"
								checked={ dedupe }
								onChange={ set( 'dedupe' ) }
							/>
						) }
					</PanelBody>
				</InspectorControls>
			) }
			<div { ...useBlockProps( { className: 'zw-sketch' } ) }>
				<div className="zw-sketch__label">
					<strong>{ title }</strong>
					<span className="zw-sketch__summary">
						{ summary( attributes, dossierOptions ) }
					</span>
				</div>
				<Sketch { ...attributes } />
			</div>
		</>
	);
}

for ( const name of Object.keys( SKETCHES ) ) {
	registerBlockType( name, { edit: Edit } );
}

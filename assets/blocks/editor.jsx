// Editor side of the Desking blocks (lib/desking.php). Built with esbuild against the wp.* globals.
const { InspectorControls, useBlockProps } = wp.blockEditor;
const { getBlockType, registerBlockType } = wp.blocks;
const { PanelBody, RangeControl, SelectControl, TextControl, ToggleControl } =
	wp.components;
const { useEntityRecords } = wp.coreData;
const { decodeEntities } = wp.htmlEntities;

const times = ( count, render ) =>
	Array.from( { length: count }, ( _, i ) => render( i ) );

// The sketches use the theme's own Tailwind classes (dist/editor.css), so they follow the breakpoints of templates/blocks/*.twig.
const WRAPPER =
	'mx-auto rounded-sm border border-gray-200 bg-white p-3 font-sans text-[13px]/snug text-gray-900';
const BOX = 'block rounded-xs bg-gray-400/50';
const BAND = 'rounded-xs bg-gray-800 p-3';

// Per block: the wrapper's classes, then a row for each part: [ classes, tiles, tile classes, image classes, text lines ].
const SKETCHES = {
	'streekomroep/top-stories': () => [
		'',
		[ 'grid grid-cols-2 gap-0.5 sm:grid-cols-[1.8fr_1fr_1fr]', 3, 'aspect-[4/5] first:col-span-2 first:aspect-[16/10] sm:aspect-auto sm:first:col-span-1 sm:first:aspect-[6/5]' ],
	],
	'streekomroep/nu-op-fmtv': () => [
		'',
		[ 'grid gap-4 sm:grid-cols-2', 2, 'h-14 first:bg-pink-300 last:bg-blue-300' ],
	],
	'streekomroep/artikel-lijst': ( count ) => [
		'',
		[ 'grid gap-4 sm:grid-cols-2 lg:grid-cols-3', count, 'flex gap-2 sm:flex-col', 'aspect-[4/3] w-1/3 flex-none sm:w-auto', 3 ],
	],
	'streekomroep/gemist': ( count ) => [
		BAND,
		[ 'grid gap-4 sm:grid-cols-2', count, 'grid grid-cols-2 items-center gap-4 sm:block md:grid', 'aspect-[330/168]', 2 ],
		[ 'mt-4 flex flex-wrap gap-2', 5, 'h-5 w-18' ],
	],
	'streekomroep/dossiers-carrousel': () => [
		'',
		[ 'grid grid-cols-3 gap-2 sm:grid-cols-4', 4, 'aspect-[9/16] max-sm:last:hidden' ],
	],
	'streekomroep/fragmenten-carrousel': () => [
		BAND,
		[ '', 1, 'grid gap-4 sm:grid-cols-2', 'aspect-video', 3 ],
		[ 'mt-4 flex gap-2 overflow-hidden sm:grid sm:grid-cols-4 sm:gap-4', 4, 'w-40 flex-none sm:w-auto', 'aspect-video', 1 ],
	],
	'streekomroep/dossier': ( count ) => [
		BAND,
		[ '', 1, 'grid gap-3 lg:grid-cols-[1fr_2fr]', 'aspect-[21/9] lg:aspect-auto lg:min-h-40', count + 2 ],
	],
};

const Sketch = ( { name, count } ) => {
	const [ className, ...rows ] = SKETCHES[ name ]( count );

	return (
		<div className={ className }>
			{ rows.map( ( [ row, tiles, tile, image, lines ], r ) => (
				<div key={ r } className={ row }>
					{ times( tiles, ( i ) =>
						lines ? (
							<div key={ i } className={ tile }>
								<i className={ `${ BOX } ${ image }` } />
								<div className="flex-auto">
									{ times( lines, ( l ) => (
										<i
											key={ l }
											className={ `${ BOX } mt-1.5 h-2 last:w-3/5` }
										/>
									) ) }
								</div>
							</div>
						) : (
							<i key={ i } className={ `${ BOX } ${ tile }` } />
						)
					) }
				</div>
			) ) }
		</div>
	);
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
			`${ count } ${ dedupe === undefined ? 'artikelen' : 'uitzendingen' }`
		);
	}
	if ( offset ) {
		parts.push( `vanaf het ${ offset + 1 }e` );
	}
	if ( dedupe !== undefined ) {
		parts.push( dedupe ? 'bij TV één per programma' : 'bij TV alle uitzendingen' );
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
								label="Bij TV één uitzending per programma"
								checked={ dedupe }
								onChange={ set( 'dedupe' ) }
							/>
						) }
					</PanelBody>
				</InspectorControls>
			) }
			<div { ...useBlockProps( { className: WRAPPER } ) }>
				<div className="mb-2">
					<strong>{ title }</strong>
					<span className="ml-2 text-gray-500">
						{ summary( attributes, dossierOptions ) }
					</span>
				</div>
				<Sketch name={ name } count={ count } />
			</div>
		</>
	);
}

for ( const name of Object.keys( SKETCHES ) ) {
	registerBlockType( name, { edit: Edit } );
}

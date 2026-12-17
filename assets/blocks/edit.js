import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { getBlockType } from '@wordpress/blocks';
import {
	PanelBody,
	RangeControl,
	SelectControl,
	TextControl,
	ToggleControl,
} from '@wordpress/components';
import { useEntityRecords } from '@wordpress/core-data';

import './sketch.css';

const Box = ( { className = '' } ) => (
	<span className={ `zw-sketch__box ${ className }` } />
);

const Lines = ( { count = 2 } ) =>
	Array.from( { length: count }, ( _, i ) => (
		<span
			key={ i }
			className={ `zw-sketch__line${
				i === count - 1 ? ' zw-sketch__line--short' : ''
			}` }
		/>
	) );

const times = ( count, render ) =>
	Array.from( { length: count }, ( _, i ) => render( i ) );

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
				<div key={ i } className="zw-sketch__tile">
					<Box />
					<div>
						<Lines count={ 3 } />
					</div>
				</div>
			) ) }
		</div>
	),
	'streekomroep/tv-gemist': ( { count } ) => (
		<div className="zw-sketch__band">
			<div className="zw-sketch__grid zw-sketch__videos">
				{ times( count, ( i ) => (
					<div key={ i } className="zw-sketch__video">
						<Box />
						<div>
							<Lines />
						</div>
					</div>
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
			<div className="zw-sketch__grid zw-sketch__fragment">
				<Box />
				<div>
					<Lines count={ 3 } />
				</div>
			</div>
			<div className="zw-sketch__row zw-sketch__fragments-row">
				{ times( 4, ( i ) => (
					<div key={ i } className="zw-sketch__fragment">
						<Box />
						<Lines count={ 1 } />
					</div>
				) ) }
			</div>
			<div className="zw-sketch__grid zw-sketch__fragments-grid">
				{ times( 4, ( i ) => (
					<div key={ i } className="zw-sketch__fragment">
						<Box />
						<Lines count={ 1 } />
					</div>
				) ) }
			</div>
		</div>
	),
	'streekomroep/dossier': ( { count } ) => (
		<div className="zw-sketch__band">
			<div className="zw-sketch__dossier">
				<Box className="zw-sketch__dossier-wide" />
				<Box className="zw-sketch__dossier-tall" />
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

function useDossiers() {
	const { records } = useEntityRecords( 'taxonomy', 'dossier', {
		per_page: -1,
		orderby: 'name',
		_fields: 'id,name',
	} );

	return records ?? [];
}

function summary( attributes, dossiers, isVideo ) {
	const { heading, dossier, count, offset, dedupe } = attributes;
	const parts = [];

	if ( heading ) {
		parts.push( `“${ heading }”` );
	}
	if ( dossier !== undefined ) {
		parts.push(
			dossiers.find( ( term ) => term.id === dossier )?.name ??
				'geen dossier gekozen'
		);
	}
	if ( count !== undefined ) {
		parts.push( `${ count } ${ isVideo ? "video's" : 'artikelen' }` );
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
export default function Edit( { name, attributes, setAttributes } ) {
	const { heading, dossier, count, offset, dedupe } = attributes;
	const dossiers = useDossiers();
	const Sketch = SKETCHES[ name ];
	const blockProps = useBlockProps( { className: 'zw-sketch' } );

	return (
		<>
			{ Object.keys( attributes ).length > 0 && (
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
								onChange={ ( value ) =>
									setAttributes( { heading: value } )
								}
							/>
						) }
						{ dossier !== undefined && (
							<SelectControl
								__next40pxDefaultSize
								label="Dossier"
								value={ dossier }
								options={ [
									{ value: 0, label: 'Kies een dossier' },
									...dossiers.map( ( term ) => ( {
										value: term.id,
										label: term.name,
									} ) ),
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
								min={ 1 }
								max={ 24 }
								value={ count }
								onChange={ ( value ) =>
									setAttributes( { count: value } )
								}
							/>
						) }
						{ offset !== undefined && (
							<RangeControl
								__next40pxDefaultSize
								label="Sla over"
								help="Zoveel nieuwste artikelen overslaan, bijvoorbeeld omdat een blok erboven ze al laat zien."
								min={ 0 }
								max={ 24 }
								value={ offset }
								onChange={ ( value ) =>
									setAttributes( { offset: value } )
								}
							/>
						) }
						{ dedupe !== undefined && (
							<ToggleControl
								label="Eén uitzending per programma"
								checked={ dedupe }
								onChange={ ( value ) =>
									setAttributes( { dedupe: value } )
								}
							/>
						) }
					</PanelBody>
				</InspectorControls>
			) }
			<div { ...blockProps }>
				<div className="zw-sketch__label">
					<strong>{ getBlockType( name )?.title }</strong>
					<span className="zw-sketch__summary">
						{ summary( attributes, dossiers, name.includes( 'tv' ) ) }
					</span>
				</div>
				<Sketch { ...attributes } />
			</div>
		</>
	);
}

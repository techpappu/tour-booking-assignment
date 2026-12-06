import { __ } from '@wordpress/i18n';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import {
	PanelBody,
	SelectControl,
	TextControl,
	RangeControl,
	ToggleControl,
} from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import ServerSideRender from '@wordpress/server-side-render';
import './editor.scss';

export default function Edit( { attributes, setAttributes } ) {
	const {
		destination,
		dateFrom,
		dateTo,
		minPrice,
		maxPrice,
		postsToShow,
		layout,
		columns,
		sortBy,
		showFilters,
	} = attributes;

	const [ destinationOptions, setDestinationOptions ] = useState( [
		{ label: __( 'All Destinations', 'tour-booking' ), value: '' },
	] );

	useEffect( () => {
		let active = true;
		apiFetch( { path: '/wp/v2/tour_destination?per_page=100' } )
			.then( ( terms ) => {
				if ( ! active || ! Array.isArray( terms ) ) {
					return;
				}
				const opts = [
					{ label: __( 'All Destinations', 'tour-booking' ), value: '' },
					...terms.map( ( term ) => ( {
						label: term.name,
						value: term.slug,
					} ) ),
				];
				setDestinationOptions( opts );
			} )
			.catch( () => {
				// Keep fallback All Destinations option if REST call fails.
			} );
		return () => {
			active = false;
		};
	}, [] );

	const blockProps = useBlockProps( {
		className: `tb-tours-grid-editor-wrap tb-layout-${ layout || 'grid' }`,
	} );

	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Tour Filters', 'tour-booking' ) } initialOpen={ true }>
					<SelectControl
						label={ __( 'Destination', 'tour-booking' ) }
						value={ destination || '' }
						options={ destinationOptions }
						onChange={ ( val ) => setAttributes( { destination: val } ) }
					/>
					<TextControl
						label={ __( 'Date From (YYYY-MM-DD)', 'tour-booking' ) }
						type="date"
						value={ dateFrom || '' }
						onChange={ ( val ) => setAttributes( { dateFrom: val } ) }
					/>
					<TextControl
						label={ __( 'Date To (YYYY-MM-DD)', 'tour-booking' ) }
						type="date"
						value={ dateTo || '' }
						onChange={ ( val ) => setAttributes( { dateTo: val } ) }
					/>
					<TextControl
						label={ __( 'Minimum Price ($ USD)', 'tour-booking' ) }
						type="number"
						min={ 0 }
						value={ minPrice !== undefined && minPrice !== null ? String( minPrice ) : '' }
						onChange={ ( val ) => setAttributes( { minPrice: val } ) }
					/>
					<TextControl
						label={ __( 'Maximum Price ($ USD)', 'tour-booking' ) }
						type="number"
						min={ 0 }
						value={ maxPrice !== undefined && maxPrice !== null ? String( maxPrice ) : '' }
						onChange={ ( val ) => setAttributes( { maxPrice: val } ) }
					/>
					<SelectControl
						label={ __( 'Sort Order', 'tour-booking' ) }
						value={ sortBy || 'date_asc' }
						options={ [
							{ label: __( 'Soonest Departure', 'tour-booking' ), value: 'date_asc' },
							{ label: __( 'Price: Low to High', 'tour-booking' ), value: 'price_asc' },
							{ label: __( 'Price: High to Low', 'tour-booking' ), value: 'price_desc' },
							{ label: __( 'Title: A–Z', 'tour-booking' ), value: 'title_asc' },
						] }
						onChange={ ( val ) => setAttributes( { sortBy: val } ) }
					/>
				</PanelBody>

				<PanelBody title={ __( 'Display Settings', 'tour-booking' ) } initialOpen={ true }>
					<SelectControl
						label={ __( 'Layout', 'tour-booking' ) }
						value={ layout || 'grid' }
						options={ [
							{ label: __( 'Grid', 'tour-booking' ), value: 'grid' },
							{ label: __( 'List', 'tour-booking' ), value: 'list' },
						] }
						onChange={ ( val ) => setAttributes( { layout: val } ) }
					/>
					{ layout !== 'list' && (
						<RangeControl
							label={ __( 'Columns', 'tour-booking' ) }
							value={ columns || 3 }
							min={ 1 }
							max={ 4 }
							onChange={ ( val ) => setAttributes( { columns: val } ) }
						/>
					) }
					<RangeControl
						label={ __( 'Tours to Show', 'tour-booking' ) }
						value={ postsToShow || 6 }
						min={ 1 }
						max={ 24 }
						onChange={ ( val ) => setAttributes( { postsToShow: val } ) }
					/>
					<ToggleControl
						label={ __( 'Show Frontend Filter Bar', 'tour-booking' ) }
						checked={ Boolean( showFilters ) }
						onChange={ ( val ) => setAttributes( { showFilters: Boolean( val ) } ) }
					/>
				</PanelBody>
			</InspectorControls>

			<div { ...blockProps }>
				<ServerSideRender
					block="tour-booking/tours-grid"
					attributes={ attributes }
				/>
			</div>
		</>
	);
}

/**
 * The JavaScript half of `includes/class-entity-fields.php`.
 *
 * A script module rather than part of the editor bundle, because that is how
 * WordPress 7.2's fields registry takes a field's JavaScript parts: the editor
 * imports each module registered for an entity and merges its default export
 * onto the fields, by field ID, in registration order. This one is registered
 * after core's, so what it exports wins.
 *
 * Hand-written and shipped as it is. It has no build step, so it uses no JSX
 * and reads `wp.element` and `wp.i18n` off the page.
 */

/**
 * The status a staged copy carries. `Status::NAME` in PHP.
 */
const STAGED = 'staged_edits_staged';

/**
 * Core's module for the same fields.
 */
const CORE_MODULE = '@wordpress/core-fields/post_type_supports';

/**
 * The fields whose rows are taken off a staged copy outright.
 */
const HIDDEN = [ 'date', 'slug', 'author', 'template', 'format' ];

/**
 * Core's own parts for these fields.
 *
 * A module's parts replace core's for the same property, so anything set
 * here has to carry core's answer for every record that is not a staged copy:
 * core hides Slug from someone who cannot edit the permalink and Author from
 * someone who cannot assign one, and this must not put those back.
 *
 * Imported defensively. If core renames or drops the module, the locked rows
 * are still hidden on a staged copy, and ordinary posts fall back to showing
 * every row.
 */
let core = {};

try {
	core = ( await import( CORE_MODULE ) ).default ?? {};
} catch {
	core = {};
}

/**
 * Whether a record is a staged copy.
 *
 * @param {Object} item The edited record.
 * @return {boolean} True for a staged copy.
 */
function isStaged( item ) {
	return STAGED === item?.status;
}

const fields = {};

for ( const id of HIDDEN ) {
	const coreIsVisible = core[ id ]?.isVisible;

	fields[ id ] = {
		isVisible: ( item ) =>
			! isStaged( item ) &&
			( 'function' === typeof coreIsVisible
				? coreIsVisible( item )
				: true ),
	};
}

/**
 * Status, which cannot be hidden the same way.
 *
 * Its row is a group (status, scheduled date, password, sticky), and DataForm
 * asks `isVisible` only of rows that are not groups. So on a staged copy it is
 * given the right word and a class the stylesheet can find, and its edit
 * control is disabled: core's list of statuses has no entry for this one and
 * every other choice is a write the server refuses.
 *
 * @param {Object} props       Render props.
 * @param {Object} props.item  The edited record.
 * @param {Object} props.field The field definition.
 * @return {*} The status, rendered.
 */
function StatusValue( props ) {
	const { createElement } = window.wp?.element ?? {};
	const { item, field } = props;

	if ( isStaged( item ) ) {
		const label =
			window.wp?.i18n?.__?.( 'Staged', 'staged-edits' ) ?? 'Staged';

		return createElement
			? createElement(
					'span',
					{ className: 'staged-edits-core-status' },
					label
			  )
			: label;
	}

	if ( createElement && 'function' === typeof core.status?.render ) {
		return createElement( core.status.render, props );
	}

	const match = ( field?.elements ?? [] ).find(
		( element ) => element.value === item?.status
	);

	return match?.label ?? item?.status ?? '';
}

fields.status = {
	render: StatusValue,
	isDisabled: ( args ) =>
		isStaged( args?.item ) ||
		( 'function' === typeof core.status?.isDisabled
			? !! core.status.isDisabled( args )
			: false ),
};

export default fields;

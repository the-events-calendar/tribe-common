/* eslint-disable inclusive-language/use-inclusive-words */
/**
 * External dependencies
 */
import React, { PureComponent } from 'react';
import PropTypes from 'prop-types';
import { noop } from 'lodash';

const ESCAPE_KEY = 27;

/*
 * The common date picker renders its calendar in the editor's shared popover area, outside the block,
 * so a click on the calendar would otherwise count as a click outside the panel that holds the field.
 */
const DATE_PICKER_POPOVER_SELECTOR = '.tribe-editor__date-input__popover';

export const EVENT_NAMESPACE = 'tribe:click:proxy';
export const dispatch = ( e ) => {
	e.target.dispatchEvent( new CustomEvent( EVENT_NAMESPACE, { bubbles: true } ) );
};
export const intercept = ( e ) => e.stopPropagation();

export default ( WrappedComponent ) => {
	/**
	 * Prevents clicks on block or blacklisted DOM elements
	 * from closing the block
	 *
	 * @class WithBlockCloser
	 * @augments {PureComponent}
	 */
	class WithBlockCloser extends PureComponent {
		static displayName = `WithBlockCloser( ${
			WrappedComponent.displayName || WrappedComponent.name || 'Component '
		}`; // eslint-disable-line max-len

		static propTypes = {
			onClose: PropTypes.func,
			onOpen: PropTypes.func,
			classNameClickBlacklist: PropTypes.arrayOf( PropTypes.string ).isRequired,
		};

		static defaultProps = {
			// The block editor's settings sidebar: `.editor-sidebar`, or `.edit-post-sidebar` in editors that predate it.
			classNameClickBlacklist: [ '.edit-post-sidebar', '.editor-sidebar' ],
			onClose: noop,
			onOpen: noop,
		};

		nodeRef = React.createRef();
		_eventNamespace = EVENT_NAMESPACE;

		/**
		 * dispatches custom events
		 *
		 * @memberof WithBlockCloser
		 * @param {Event} e event
		 */
		_dispatchClickProxyEvent = dispatch;

		// Prevent CustomEvents from propagating to document proxy listeners
		_interceptClickProxyEvent = intercept;

		constructor( props ) {
			super( props );
			this.state = { isOpen: false };
		}

		open = () => {
			this.setState( { isOpen: true } );
			this.props.onOpen();
		};

		/**
		 * keydown handler
		 *
		 * @memberof WithBlockCloser
		 * @param {Event} e event
		 */
		handleKeyDown = ( e ) => {
			if ( e.keyCode === ESCAPE_KEY ) {
				this.setState( { isOpen: false } );
				this.props.onClose();
			}
		};

		/**
		 * Closes the block on a click proxy event, unless the click landed in a date picker popover or a blacklisted node.
		 *
		 * @since 6.14.2 Stopped closing the block on clicks inside a date picker popover.
		 *
		 * @memberof WithBlockCloser
		 * @param {CustomEvent} e The click proxy event, dispatched on the clicked element.
		 */
		handleClick = ( e ) => {
			if ( this._isIgnoredClickTarget( e.target ) ) {
				return;
			}

			this.setState( { isOpen: false } );
			this.props.onClose();
		};

		componentDidUpdate( prevProps, prevState ) {
			if ( prevState.isOpen !== this.state.isOpen ) {
				this.state.isOpen ? this._addEventListeners() : this._removeEventListeners();
			}
		}

		componentWillUnmount() {
			this._removeEventListeners();
		}

		get blacklistedNodes() {
			const classNames = this.props.classNameClickBlacklist.join( ', ' );
			return Array.from( document.querySelectorAll( classNames ) );
		}

		get node() {
			return this.nodeRef.current;
		}

		/**
		 * Whether a click on the target should leave the block open.
		 *
		 * The check runs at click time because a popover, or a blacklisted node, can mount after
		 * the listeners were added when the block opened.
		 *
		 * The block editor forwards clicks from its canvas iframe to the parent document by dispatching a
		 * copy on the iframe element, which hides where in the canvas the click landed. A click on the
		 * iframe holding the block is that copy, so it is ignored.
		 *
		 * @since 6.14.2
		 * @since 6.14.3 Stopped treating clicks the block editor forwards from the iframe holding the block as outside clicks.
		 *
		 * @memberof WithBlockCloser
		 * @param {EventTarget} target The clicked element.
		 *
		 * @return {boolean} Whether the target is the iframe holding the block, or is inside a date picker popover or a blacklisted node.
		 */
		_isIgnoredClickTarget( target ) {
			if ( typeof target?.closest !== 'function' ) {
				return false;
			}

			if ( target === this.node?.ownerDocument.defaultView?.frameElement ) {
				return true;
			}

			const selectors = [ DATE_PICKER_POPOVER_SELECTOR, ...this.props.classNameClickBlacklist ].join( ', ' );

			return target.closest( selectors ) !== null;
		}

		_addEventListeners() {
			// Intercept custom events bubbled in block or blacklisted nodes
			this.node.addEventListener( this._eventNamespace, this._interceptClickProxyEvent );
			this.blacklistedNodes.forEach( ( node ) =>
				node.addEventListener( this._eventNamespace, this._interceptClickProxyEvent )
			);

			// Wait to receive custom events, if not intercepted, then go to click handler
			document.addEventListener( this._eventNamespace, this.handleClick );
			// Dispatch custom event on regular clicks
			document.addEventListener( 'click', this._dispatchClickProxyEvent );

			// Close on certain keypresses
			document.addEventListener( 'keydown', this.handleKeyDown );
		}

		_removeEventListeners() {
			this.node.removeEventListener( this._eventNamespace, this._interceptClickProxyEvent );
			this.blacklistedNodes.forEach( ( node ) =>
				node.removeEventListener( this._eventNamespace, this._interceptClickProxyEvent )
			);

			document.removeEventListener( 'keydown', this.handleKeyDown );
			document.removeEventListener( this._eventNamespace, this.handleClick );
			document.removeEventListener( 'click', this._dispatchClickProxyEvent );
		}

		render() {
			const additionalProps = { open: this.open, isOpen: this.state.isOpen };

			return (
				<div ref={ this.nodeRef }>
					<WrappedComponent { ...this.props } { ...additionalProps } />
				</div>
			);
		}
	}

	return WithBlockCloser;
};

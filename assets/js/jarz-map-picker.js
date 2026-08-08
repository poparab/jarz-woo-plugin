/**
 * Jarz map pin picker -- MapLibre GL JS + raster OSM tiles.
 *
 * Design constraints, in the order they mattered:
 *
 * 1. NOTHING HERE MAY BREAK A CHECKOUT. Every entry point is wrapped, the map is
 *    built lazily, and if MapLibre is missing, the tile server is down, WebGL is
 *    unavailable or the browser is ancient, the picker replaces itself with a
 *    one-line notice and the two hidden inputs simply stay empty. The order still
 *    submits.
 *
 * 2. MOBILE FIRST. Almost every order here comes from a phone. That drives the
 *    fixed-height touch canvas, `cooperativeGestures` (so a one-finger drag scrolls
 *    the checkout instead of trapping the page inside the map), a large tap target
 *    for "use my location", and treating a tap on the map as "put the pin here".
 *
 * 3. THE MAP IS OFTEN INVISIBLE WHEN IT IS CREATED. Checkout templates hide and
 *    re-show blocks (shipping toggles, accordions, block-editor layouts). A
 *    MapLibre canvas created at zero height renders as a grey box forever, so an
 *    IntersectionObserver + ResizeObserver call `resize()` when it finally appears.
 *
 * 4. THE MAP IS ALSO OFTEN RE-RENDERED. WooCommerce replaces the whole checkout
 *    review/order section over AJAX on every address change, which can wipe or
 *    duplicate the container. Instances are tracked per element and re-initialised
 *    on `updated_checkout`, and the hidden inputs are re-populated from the last
 *    known pin so an AJAX refresh cannot silently drop it.
 */
( function () {
	'use strict';

	var CFG = window.jarzWooMap || {};
	var instances = [];

	function t( key, fallback ) {
		var strings = CFG.i18n || {};
		return strings[ key ] || fallback || '';
	}

	function num( value ) {
		var parsed = parseFloat( value );
		return isFinite( parsed ) ? parsed : null;
	}

	/**
	 * Same three rejections as the PHP and Python sides: range, non-numeric, and
	 * Null Island -- which is exactly what an empty field or a failed geolocation
	 * looks like, and never a real Egyptian delivery address.
	 */
	function validPin( lat, lng ) {
		var la = num( lat );
		var ln = num( lng );
		if ( la === null || ln === null ) {
			return null;
		}
		if ( Math.abs( la ) > 90 || Math.abs( ln ) > 180 ) {
			return null;
		}
		if ( Math.abs( la ) < 0.0000005 && Math.abs( ln ) < 0.0000005 ) {
			return null;
		}
		return { lat: Math.round( la * 1e6 ) / 1e6, lng: Math.round( ln * 1e6 ) / 1e6 };
	}

	function rasterStyle() {
		return {
			version: 8,
			sources: {
				'jarz-osm': {
					type: 'raster',
					tiles: [ CFG.tileUrl || 'https://tile.openstreetmap.org/{z}/{x}/{y}.png' ],
					tileSize: CFG.tileSize || 256,
					maxzoom: CFG.maxZoom || 19,
					attribution: CFG.attribution || '&copy; OpenStreetMap'
				}
			},
			layers: [
				{
					id: 'jarz-osm',
					type: 'raster',
					source: 'jarz-osm'
				}
			]
		};
	}

	function Picker( root ) {
		this.root = root;
		this.canvas = root.querySelector( '[data-role="canvas"]' );
		this.latInput = root.querySelector( '[data-role="lat"]' );
		this.lngInput = root.querySelector( '[data-role="lng"]' );
		this.accInput = root.querySelector( '[data-role="accuracy"]' );
		this.stateEl = root.querySelector( '[data-role="state"]' );
		this.locateBtn = root.querySelector( '[data-role="locate"]' );
		this.clearBtn = root.querySelector( '[data-role="clear"]' );
		this.map = null;
		this.marker = null;
		this.pin = validPin( this.latInput && this.latInput.value, this.lngInput && this.lngInput.value );
		this.accuracy = this.accInput ? num( this.accInput.value ) : null;
	}

	Picker.prototype.fail = function ( message ) {
		if ( this.canvas ) {
			this.canvas.innerHTML = '';
			this.canvas.classList.add( 'jarz-map-picker__canvas--failed' );
			this.canvas.removeAttribute( 'aria-hidden' );
			this.canvas.textContent = message || t( 'pin_map_failed' );
		}
		if ( this.locateBtn ) {
			this.locateBtn.hidden = true;
		}
	};

	Picker.prototype.setState = function ( text ) {
		if ( this.stateEl ) {
			this.stateEl.textContent = text;
		}
	};

	Picker.prototype.syncInputs = function () {
		if ( this.latInput ) {
			this.latInput.value = this.pin ? String( this.pin.lat ) : '';
		}
		if ( this.lngInput ) {
			this.lngInput.value = this.pin ? String( this.pin.lng ) : '';
		}
		if ( this.accInput ) {
			this.accInput.value = this.pin && this.accuracy !== null ? String( Math.round( this.accuracy * 100 ) / 100 ) : '';
		}
		if ( this.clearBtn ) {
			this.clearBtn.hidden = ! this.pin;
		}

		if ( ! this.pin ) {
			this.setState( t( 'pin_none' ) );
			return;
		}

		var label = t( 'pin_saved' );
		if ( this.accuracy !== null && this.accuracy > 0 ) {
			label += ' — ' + t( 'pin_accuracy', 'Accuracy: about %s m' ).replace( '%s', String( Math.round( this.accuracy ) ) );
		}
		this.setState( label );
	};

	/**
	 * Move the pin. `accuracy` is only meaningful for a browser-measured position,
	 * so a hand-dragged pin clears it rather than inheriting a radius that was
	 * measured somewhere else -- the same rule the ERPNext side enforces on the
	 * Address record.
	 */
	Picker.prototype.setPin = function ( lat, lng, accuracy, recenter ) {
		var pin = validPin( lat, lng );
		if ( ! pin ) {
			return;
		}
		this.pin = pin;
		this.accuracy = typeof accuracy === 'number' && isFinite( accuracy ) ? accuracy : null;

		if ( this.marker ) {
			this.marker.setLngLat( [ pin.lng, pin.lat ] );
		}
		if ( this.map && recenter ) {
			this.map.easeTo( {
				center: [ pin.lng, pin.lat ],
				zoom: Math.max( this.map.getZoom(), CFG.pinnedZoom || 16 ),
				duration: 350
			} );
		}
		this.syncInputs();
	};

	Picker.prototype.clearPin = function () {
		this.pin = null;
		this.accuracy = null;
		if ( this.marker ) {
			// Park the marker at the current centre; it stays draggable so the
			// customer can put a pin back without hunting for a control.
			var c = this.map ? this.map.getCenter() : { lat: CFG.defaultLat, lng: CFG.defaultLng };
			this.marker.setLngLat( [ c.lng, c.lat ] );
		}
		this.syncInputs();
	};

	Picker.prototype.locate = function () {
		var self = this;

		if ( ! navigator.geolocation ) {
			self.setState( t( 'pin_unsupported' ) );
			return;
		}

		self.setState( t( 'pin_locating' ) );
		if ( self.locateBtn ) {
			self.locateBtn.disabled = true;
		}

		navigator.geolocation.getCurrentPosition(
			function ( position ) {
				if ( self.locateBtn ) {
					self.locateBtn.disabled = false;
				}
				var coords = position && position.coords ? position.coords : null;
				if ( ! coords ) {
					self.setState( t( 'pin_denied' ) );
					return;
				}
				self.setPin( coords.latitude, coords.longitude, coords.accuracy, true );
			},
			function () {
				// Denied, timed out, or blocked because the page is not HTTPS.
				// All three are the customer's business, not an error state.
				if ( self.locateBtn ) {
					self.locateBtn.disabled = false;
				}
				self.setState( t( 'pin_denied' ) );
			},
			{
				enableHighAccuracy: true,
				timeout: 10000,
				maximumAge: 60000
			}
		);
	};

	Picker.prototype.init = function () {
		var self = this;

		if ( ! this.canvas || ! this.latInput || ! this.lngInput ) {
			return;
		}
		if ( ! window.maplibregl || typeof window.maplibregl.Map !== 'function' ) {
			this.fail();
			return;
		}
		if ( window.maplibregl.supported && ! window.maplibregl.supported() ) {
			// No WebGL. Common on old Android WebViews, which are still out there.
			this.fail();
			return;
		}

		var start = this.pin || { lat: CFG.defaultLat || 30.0444, lng: CFG.defaultLng || 31.2357 };
		var zoom = this.pin ? ( CFG.pinnedZoom || 16 ) : ( CFG.defaultZoom || 11 );

		try {
			this.map = new window.maplibregl.Map( {
				container: this.canvas,
				style: rasterStyle(),
				center: [ start.lng, start.lat ],
				zoom: zoom,
				attributionControl: false,
				// One finger scrolls the page; two fingers pan the map. Without
				// this the map swallows the scroll and the customer cannot reach
				// the Place Order button on a phone.
				cooperativeGestures: true
			} );
		} catch ( e ) {
			this.fail();
			return;
		}

		this.map.on( 'error', function () {
			// Tile 404s and style errors fire here. Not fatal -- a partly drawn
			// map is still usable for dropping a pin -- so it is swallowed
			// rather than turned into a customer-facing failure.
		} );

		this.map.addControl( new window.maplibregl.NavigationControl( { showCompass: false } ), CFG.isRtl ? 'top-left' : 'top-right' );

		this.marker = new window.maplibregl.Marker( { draggable: true, color: '#c0392b' } )
			.setLngLat( [ start.lng, start.lat ] )
			.addTo( this.map );

		this.marker.on( 'dragend', function () {
			var pos = self.marker.getLngLat();
			self.setPin( pos.lat, pos.lng, null, false );
		} );

		this.map.on( 'click', function ( event ) {
			self.setPin( event.lngLat.lat, event.lngLat.lng, null, false );
		} );

		if ( this.locateBtn ) {
			this.locateBtn.addEventListener( 'click', function ( event ) {
				event.preventDefault();
				self.locate();
			} );
		}
		if ( this.clearBtn ) {
			this.clearBtn.addEventListener( 'click', function ( event ) {
				event.preventDefault();
				self.clearPin();
			} );
		}

		this.watchVisibility();
		this.canvas.removeAttribute( 'aria-hidden' );
		this.setState( this.pin ? t( 'pin_saved' ) : t( 'pin_drag_hint' ) );
		this.syncInputs();
	};

	/**
	 * A map built inside a hidden or zero-height container renders as a grey box
	 * and never recovers on its own. Both observers exist because checkout
	 * templates manage to trigger each case separately.
	 */
	Picker.prototype.watchVisibility = function () {
		var self = this;
		var resize = function () {
			if ( self.map ) {
				self.map.resize();
			}
		};

		if ( 'IntersectionObserver' in window ) {
			var io = new IntersectionObserver( function ( entries ) {
				entries.forEach( function ( entry ) {
					if ( entry.isIntersecting ) {
						resize();
					}
				} );
			} );
			io.observe( this.canvas );
		}

		if ( 'ResizeObserver' in window ) {
			var ro = new ResizeObserver( resize );
			ro.observe( this.canvas );
		}

		window.addEventListener( 'orientationchange', resize );
		// Last resort for themes that reveal the block with a CSS transition.
		window.setTimeout( resize, 600 );
	};

	function boot() {
		var nodes = document.querySelectorAll( '[data-jarz-map-picker]' );
		Array.prototype.forEach.call( nodes, function ( node ) {
			if ( node.getAttribute( 'data-jarz-initialised' ) === '1' ) {
				return;
			}
			node.setAttribute( 'data-jarz-initialised', '1' );
			var picker = new Picker( node );
			instances.push( picker );
			try {
				picker.init();
			} catch ( e ) {
				picker.fail();
			}
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', boot );
	} else {
		boot();
	}

	/*
	 * WooCommerce rebuilds parts of the checkout over AJAX on every address or
	 * shipping change. If our block is inside the replaced markup the container is
	 * new (needs initialising) and the previous hidden inputs are gone (the pin
	 * would be silently lost on submit). Re-boot, then re-apply the last known pin.
	 */
	if ( window.jQuery ) {
		window.jQuery( document.body ).on( 'updated_checkout updated_shipping_method', function () {
			var remembered = null;
			instances.forEach( function ( picker ) {
				if ( picker.pin ) {
					remembered = { pin: picker.pin, accuracy: picker.accuracy };
				}
			} );

			instances = instances.filter( function ( picker ) {
				return document.body.contains( picker.root );
			} );

			boot();

			if ( remembered ) {
				instances.forEach( function ( picker ) {
					if ( ! picker.pin ) {
						picker.setPin( remembered.pin.lat, remembered.pin.lng, remembered.accuracy, false );
					}
				} );
			}
		} );
	}
}() );

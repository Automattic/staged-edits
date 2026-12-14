#!/usr/bin/env node
// Generates the capture-driven scene compositions from scenes/*.json.
//
// A scene spec is a shot list over real captures: stages (one browser window
// at a time, holding capture plates; `kind` "site" or "admin" picks the window
// chrome, `url` and `label` say which view it is, `cursor.label` names who is
// acting), and beats keyed to the narration's cue words — frame changes, frame
// steps, camera moves, callouts, a pointer. No on-screen copy: the demo and
// the narration do the talking. Frame references resolve here, from captures/*.json, so a
// recapture is followed by `node scripts/scenes.mjs` and nothing else.
// Timing resolves at render time from window.WT (scripts/build.mjs), so a
// re-voice needs no regeneration.
//
// Frame references:  "seq#N"   frame N of captures/<seq>/
//                    "seq#@k"  frame number k from captures/<file>.json frames
//                    "seq#last"
//                    "name"    the still captures/<name>.png
// Boxes:             "a3.boxes.a3Edit.para" (path into window.WT.capture),
//                    or { x, y, w, h } in capture CSS px.
// Times:             seconds, "line", "line+0.3", "cue:word-0.2", "end-0.5".
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve( path.dirname( fileURLToPath( import.meta.url ) ), '..' );
const rel = ( ...p ) => path.join( ROOT, ...p );
const captureMeta = {};
const captureFiles = {};
for ( const f of fs.readdirSync( rel( 'captures' ) ) ) {
	if ( /^(a\d+[a-z-]*|site)\.json$/.test( f ) ) {
		const data = JSON.parse( fs.readFileSync( rel( 'captures', f ), 'utf8' ) );
		captureFiles[ f.replace( /\.json$/, '' ) ] = data;
		Object.assign( captureMeta, data.frames || {} );
	}
}

// A box in capture CSS px, from a path like "a3.boxes.a3Edit.para" or a literal.
function boxOf( spec ) {
	let b = spec;
	if ( typeof spec === 'string' ) {
		const [ file, ...keys ] = spec.split( '.' );
		b = keys.reduce( ( o, k ) => ( o == null ? o : o[ k ] ), captureFiles[ file ] );
	}
	if ( ! b ) {
		throw new Error( `no box at ${ JSON.stringify( spec ) }` );
	}
	return { x: b.x, y: b.y, w: b.w ?? b.width, h: b.h ?? b.height };
}
// A point: a box's centre (plus dx/dy), or a literal [x, y].
function pointOf( spec ) {
	if ( Array.isArray( spec ) ) {
		return { x: spec[ 0 ], y: spec[ 1 ] };
	}
	const o = typeof spec === 'string' ? { box: spec } : spec;
	const b = boxOf( o.box );
	return { x: b.x + b.w / 2 + ( o.dx || 0 ), y: b.y + b.h / 2 + ( o.dy || 0 ) };
}
const seqLength = ( seq ) => fs.readdirSync( rel( 'captures', seq ) ).filter( ( f ) => /^\d{4}\.png$/.test( f ) ).length;

function frameNumber( seq, ref ) {
	if ( ref === 'last' ) {
		return seqLength( seq );
	}
	const m = /^@(\w+)([+-]\d+)?$/.exec( ref );
	if ( m ) {
		if ( ! ( m[ 1 ] in captureMeta ) ) {
			throw new Error( `unknown frame key @${ m[ 1 ] }` );
		}
		return captureMeta[ m[ 1 ] ] + Number( m[ 2 ] || 0 );
	}
	return Number( ref );
}

const esc = ( s ) => String( s ).replace( /&/g, '&amp;' ).replace( /</g, '&lt;' ).replace( /"/g, '&quot;' );

function generate( spec ) {
	const P = spec.prefix;
	const plates = {}; // stage -> Map(ref -> dom id)
	const html = [];
	const refId = ( stage, ref ) => {
		const id = plates[ stage ]?.get( ref );
		if ( ! id ) {
			throw new Error( `${ spec.scene }: ${ stage } has no plate ${ ref }` );
		}
		return id;
	};

	// Stages and their plates.
	for ( const st of spec.stages ) {
		plates[ st.id ] = new Map();
		const imgs = [];
		for ( const pl of st.plates ) {
			if ( pl.seq ) {
				const n = seqLength( pl.seq );
				for ( let i = 1; i <= n; i++ ) {
					const id = `${ P }-${ st.id }-${ pl.seq.replace( /[^a-z0-9]/gi, '' ) }-${ i }`;
					plates[ st.id ].set( `${ pl.seq }#${ i }`, id );
					imgs.push( `<img id="${ id }" class="plate" src="captures/${ pl.seq }/${ String( i ).padStart( 4, '0' ) }.png" alt="" />` );
				}
			} else {
				const id = `${ P }-${ st.id }-${ pl.still.replace( /[^a-z0-9]/gi, '' ) }`;
				plates[ st.id ].set( pl.still, id );
				imgs.push( `<img id="${ id }" class="plate" src="captures/${ pl.still }.png" alt="${ esc( pl.alt || '' ) }" />` );
			}
		}
		const chips = ( st.chips || [] ).map(
			( c, i ) => `<div id="${ P }-${ st.id }-chip${ i }" class="chip chip-${ c.kind || 'neutral' }">${ esc( c.text ) }</div>`
		);
		const lock = '<svg viewBox="0 0 14 16" aria-hidden="true"><rect x="1" y="7" width="12" height="8" rx="2" fill="currentColor"/><path d="M4 7V5a3 3 0 0 1 6 0v2" fill="none" stroke="currentColor" stroke-width="1.6"/></svg>';
		const tag = st.cursor ? `<div class="tag${ st.cursor.kind === 'gold' ? ' tag-gold' : '' }">${ esc( st.cursor.label ) }</div>` : '';
		html.push( `    <div id="${ P }-${ st.id }" class="stage ${ st.kind === 'site' ? 'site' : 'admin' }">
      <div class="bar"><i></i><i></i><i></i><span class="url" data-layout-ignore>${ lock }${ esc( st.url || '' ) }</span><span class="lbl">${ esc( st.label ) }</span></div>
      <div class="viewport">
        <div id="${ P }-${ st.id }-cam" class="cam">
          ${ imgs.join( '\n          ' ) }
          <div id="${ P }-${ st.id }-callout" class="callout"></div>
          <div id="${ P }-${ st.id }-cursor" class="cursor"><svg viewBox="0 0 26 38" aria-hidden="true"><path d="M2 2 L2 31 L9.5 24 L14.5 35.5 L19 33.5 L14 22.5 L24 22.5 Z" fill="#13191e" stroke="#ffffff" stroke-width="2" stroke-linejoin="round"/></svg>${ tag }</div>
        </div>
      </div>
      ${ chips.join( '\n      ' ) }
    </div>` );
	}

	// Resolve frame references in beats to DOM ids.
	const resolve = ( stage, ref ) => {
		const [ seq, n ] = ref.includes( '#' ) ? ref.split( '#' ) : [ ref, null ];
		return n === null ? refId( stage, seq ) : refId( stage, `${ seq }#${ frameNumber( seq, n ) }` );
	};
	const callouts = {}; // stage -> [html]
	let k = 0;
	const beats = spec.beats.map( ( b ) => {
		const o = { ...b };
		if ( b.cam ) {
			const f = b.cam.focus ? pointOf( b.cam.focus ) : { x: 720, y: 450 };
			o.cam = { z: b.cam.z ?? 1, fx: f.x + ( b.cam.dx || 0 ), fy: f.y + ( b.cam.dy || 0 ), dur: b.cam.dur, ease: b.cam.ease };
		}
		if ( b.callout ) {
			const bx = boxOf( b.callout );
			const pad = b.pad ?? 14;
			const cid = `${ P }-${ b.stage }-co${ k++ }`;
			( callouts[ b.stage ] ||= [] ).push( `<div id="${ cid }" class="callout" style="left: ${ Math.round( bx.x - pad ) }px; top: ${ Math.round( bx.y - pad ) }px; width: ${ Math.round( bx.w + 2 * pad ) }px; height: ${ Math.round( bx.h + 2 * pad ) }px"></div>` );
			o.callout = cid;
		}
		if ( b.cursor ) {
			const from = pointOf( b.cursor.from ), to = pointOf( b.cursor.to );
			// The arrow's tip is its top-left; land it a few px inside the target.
			o.cursor = { fx: from.x, fy: from.y, tx: to.x - 4, ty: to.y - 6, dur: b.cursor.dur };
		}
		if ( b.frame ) {
			o.frame = resolve( b.stage, b.frame );
		}
		if ( b.step ) {
			const [ seq, a ] = b.step[ 0 ].split( '#' );
			const z = b.step[ 1 ].split( '#' )[ 1 ];
			const from = frameNumber( seq, a ), to = frameNumber( seq, z );
			o.step = [];
			for ( let i = from; i <= to; i++ ) {
				o.step.push( refId( b.stage, `${ seq }#${ i }` ) );
			}
		}
		return o;
	} );
	const initial = Object.fromEntries( spec.stages.map( ( st ) => [ st.id, resolve( st.id, st.initial ) ] ) );
	const cam0 = Object.fromEntries(
		spec.stages.map( ( st ) => {
			const c = st.cam0 || {};
			const f = c.focus ? pointOf( c.focus ) : { x: 720, y: 450 };
			return [ st.id, { z: c.z ?? 1, fx: f.x + ( c.dx || 0 ), fy: f.y + ( c.dy || 0 ) } ];
		} )
	);
	// Callout elements go inside their stage's camera.
	for ( const st of spec.stages ) {
		const i = html.findIndex( ( h ) => h.includes( `id="${ P }-${ st.id }-callout"` ) );
		html[ i ] = html[ i ].replace( `<div id="${ P }-${ st.id }-callout" class="callout"></div>`, ( callouts[ st.id ] || [] ).join( '\n          ' ) );
	}
	const firstStage = spec.stages[ 0 ].id;

	const css = fs.readFileSync( rel( 'scripts/scene.css' ), 'utf8' );
	const runtime = fs.readFileSync( rel( 'scripts/scene-runtime.js' ), 'utf8' );
	const cfg = { scene: spec.scene, line: spec.line, prefix: P, stages: spec.stages.map( ( s ) => s.id ), initial, cam0, firstStage, beats, exit: spec.exit !== false };
	const initialCss = Object.values( initial ).map( ( id ) => `#root #${ id }` ).join( ', ' );

	return `<template>
  <!-- Generated by scripts/scenes.mjs from scenes/${ spec.scene }.json. Edit the spec. -->
  <style>
${ css }
    ${ initialCss } { opacity: 1; }
    #root #${ P }-${ firstStage } { opacity: 1; }
  </style>
  <div id="root" data-composition-id="${ spec.scene }" data-width="1920" data-height="1080">
${ html.join( '\n' ) }${ spec.illustrative ? `\n    <div id="${ P }-flag" class="flag">${ esc( spec.illustrative ) }</div>` : '' }
  </div>
  <script>
    (function () {
      const CFG = ${ JSON.stringify( cfg ) };
${ runtime }
    })();
  </script>
</template>
`;
}

const only = process.argv[ 2 ];
for ( const f of fs.readdirSync( rel( 'scenes' ) ).filter( ( f ) => f.endsWith( '.json' ) ) ) {
	const spec = JSON.parse( fs.readFileSync( rel( 'scenes', f ), 'utf8' ) );
	if ( only && spec.scene !== only ) {
		continue;
	}
	fs.writeFileSync( rel( 'compositions', `${ spec.scene }.html` ), generate( spec ) );
	console.log( `compositions/${ spec.scene }.html` );
}

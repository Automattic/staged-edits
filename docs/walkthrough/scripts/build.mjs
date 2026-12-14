#!/usr/bin/env node
// Turns the narration data into the film's timing.
//
//   narration/lines.json                    the script, scene by scene (hand-edited)
//   assets/audio/narration/durations.json   from scripts/narrate.sh
//
// → assets/audio/narration/<id>.m4a     browser-playable copies of each line
// → assets/audio/narration/words/<id>.json   word timings (local whisper.cpp)
// → timing.js                            window.WT: scene and line starts, cue words
// → index.html                           index.template.html with the scene hosts
//                                        and narration <audio> placed by that timing
//
// Re-voicing the film is scripts/narrate.sh then this. No scene file holds a
// hard-coded narration time; scenes read window.WT.
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve( path.dirname( fileURLToPath( import.meta.url ) ), '..' );
const rel = ( ...p ) => path.join( ROOT, ...p );
const AUDIO = rel( 'assets/audio/narration' );
// A whisper.cpp model for word timings. Use medium or larger: base collapsed a
// whole sentence onto "WP-CLI". WHISPER_MODEL wins; otherwise the usual places.
const WHISPER_MODEL =
	process.env.WHISPER_MODEL ||
	[
		path.join( os.homedir(), '.cache/whisper.cpp/ggml-medium.bin' ),
		path.join( os.homedir(), '.cache/whisper/ggml-medium.bin' ),
		'/opt/homebrew/share/whisper-cpp/ggml-medium.bin',
		'/usr/local/share/whisper-cpp/ggml-medium.bin',
	].find( ( m ) => fs.existsSync( m ) );
if ( ! WHISPER_MODEL ) {
	throw new Error( 'No whisper.cpp model found: set WHISPER_MODEL to a ggml-medium.bin (or larger).' );
}

const spec = JSON.parse( fs.readFileSync( rel( 'narration/lines.json' ), 'utf8' ) );
const durations = JSON.parse( fs.readFileSync( path.join( AUDIO, 'durations.json' ), 'utf8' ) );
const round = ( n ) => Math.round( n * 1000 ) / 1000;
const norm = ( w ) => w.toLowerCase().replace( /[^a-z0-9']/g, '' );
const newer = ( a, b ) => fs.existsSync( b ) && fs.statSync( b ).mtimeMs >= fs.statSync( a ).mtimeMs;

function run( cmd, args ) {
	execFileSync( cmd, args, { stdio: [ 'ignore', 'ignore', 'pipe' ] } );
}

// Word timings for one line, cached next to the audio and keyed on its text.
function words( line ) {
	const aiff = path.join( AUDIO, 'audio', `${ line.id }.aiff` );
	const dir = path.join( AUDIO, 'words' );
	const out = path.join( dir, `${ line.id }.json` );
	if ( newer( aiff, out ) ) {
		const cached = JSON.parse( fs.readFileSync( out, 'utf8' ) );
		if ( cached.text === line.text && cached.model === path.basename( WHISPER_MODEL ) ) {
			return cached.words;
		}
	}
	fs.mkdirSync( dir, { recursive: true } );
	const tmp = fs.mkdtempSync( path.join( os.tmpdir(), 'wt-' ) );
	const wav = path.join( tmp, 'line.wav' );
	run( 'ffmpeg', [ '-hide_banner', '-loglevel', 'error', '-y', '-i', aiff, '-ar', '16000', '-ac', '1', wav ] );
	run( 'whisper-cli', [ '-m', WHISPER_MODEL, '-f', wav, '-ml', '1', '-sow', '-oj', '-of', path.join( tmp, 'w' ), '-np' ] );
	const json = JSON.parse( fs.readFileSync( path.join( tmp, 'w.json' ), 'utf8' ) );
	fs.rmSync( tmp, { recursive: true, force: true } );
	const list = json.transcription
		.map( ( t ) => ( { w: t.text.trim(), from: t.offsets.from / 1000, to: t.offsets.to / 1000 } ) )
		.filter( ( t ) => norm( t.w ) );
	fs.writeFileSync( out, JSON.stringify( { text: line.text, model: path.basename( WHISPER_MODEL ), words: list }, null, '\t' ) );
	return list;
}

// A browser-playable copy of each line (Chrome has no AIFF decoder).
function m4a( line ) {
	const aiff = path.join( AUDIO, 'audio', `${ line.id }.aiff` );
	const out = path.join( AUDIO, `${ line.id }.m4a` );
	if ( ! newer( aiff, out ) ) {
		// Each line to about -16 LUFS, peaks under -1.5 dBTP, so the voice sits
		// evenly over the bed and the mix lands in range without a master pass.
		run( 'ffmpeg', [ '-hide_banner', '-loglevel', 'error', '-y', '-i', aiff, '-af', 'loudnorm=I=-16:TP=-1.5:LRA=11', '-c:a', 'aac', '-b:a', '192k', '-ar', '48000', out ] );
	}
	return `assets/audio/narration/${ line.id }.m4a`;
}

const D = spec.defaults;
const scenes = {};
const lines = {};
let t = 0;
for ( const scene of spec.scenes ) {
	const own = spec.lines.filter( ( l ) => l.scene === scene.id );
	const start = t;
	let cursor = start + ( scene.leadIn ?? D.leadIn );
	own.forEach( ( line, i ) => {
		const dur = durations[ line.id ];
		if ( ! dur ) {
			throw new Error( `no duration for ${ line.id }: run scripts/narrate.sh` );
		}
		const ws = words( line );
		const cues = {};
		let from = 0;
		for ( const cue of line.cues || [] ) {
			// Whisper sometimes joins words ("private-staged"): match any hyphen part.
			const k = ws.findIndex( ( w, j ) => j >= from && w.w.split( /[-\u2013]/ ).some( ( part ) => norm( part ) === norm( cue ) ) );
			if ( k < 0 ) {
				throw new Error( `${ line.id }: cue "${ cue }" not heard in the audio` );
			}
			cues[ cue ] = round( cursor - start + ws[ k ].from );
			from = k + 1;
		}
		lines[ line.id ] = {
			scene: scene.id,
			start: round( cursor - start ),
			absStart: round( cursor ),
			duration: round( dur ),
			cues,
			src: m4a( line ),
		};
		cursor += dur + ( i < own.length - 1 ? line.gapAfter ?? D.gapAfter : 0 );
	} );
	const end = cursor + ( scene.tail ?? D.tail );
	scenes[ scene.id ] = { start: round( start ), duration: round( end - start ), act: scene.act };
	t = end;
}
const total = round( t );

// Capture metadata (element boxes in CSS px, frame indices) so overlays follow
// a recapture instead of hard-coding where the UI was last time.
const capture = {};
for ( const f of fs.existsSync( rel( 'captures' ) ) ? fs.readdirSync( rel( 'captures' ) ) : [] ) {
	if ( /^(a\d+[a-z-]*|site)\.json$/.test( f ) ) {
		capture[ f.replace( /\.json$/, '' ) ] = JSON.parse( fs.readFileSync( rel( 'captures', f ), 'utf8' ) );
	}
}

fs.writeFileSync(
	rel( 'timing.js' ),
	'// Generated by scripts/build.mjs from narration/lines.json and captures/*.json. Do not edit.\n' +
		`window.WT = ${ JSON.stringify( { total, scenes, lines, capture }, null, '\t' ) };\n`
);

// ---- Sound: music bed and effects (scripts/sound.sh makes the files) --------
const sound = fs.existsSync( rel( 'narration/sound.json' ) ) ? JSON.parse( fs.readFileSync( rel( 'narration/sound.json' ), 'utf8' ) ) : null;
const timeIn = ( sceneId, lineId, expr ) => {
	const L = lines[ lineId ], S = scenes[ sceneId ];
	const m = /^(cue:([a-z0-9']+)|line|end|start)\s*(([+-])\s*([0-9.]+))?$/i.exec( String( expr ).trim() );
	if ( typeof expr === 'number' ) {
		return S.start + expr;
	}
	let base = 0;
	if ( m[ 2 ] ) {
		base = L.cues[ m[ 2 ] ];
	} else if ( m[ 1 ] === 'line' ) {
		base = L.start;
	} else if ( m[ 1 ] === 'end' ) {
		base = S.duration;
	}
	return S.start + base + ( m[ 3 ] ? Number( m[ 5 ] ) * ( m[ 4 ] === '-' ? -1 : 1 ) : 0 );
};
const sfx = [];
if ( sound ) {
	const hits = [ ...sound.cues ];
	// Every click a generated scene shows gets a click sound.
	for ( const f of fs.readdirSync( rel( 'scenes' ) ).filter( ( f ) => f.endsWith( '.json' ) ) ) {
		const sp = JSON.parse( fs.readFileSync( rel( 'scenes', f ), 'utf8' ) );
		for ( const b of sp.beats.filter( ( b ) => b.click ) ) {
			hits.push( { effect: 'click', scene: sp.scene, line: sp.line, at: b.at } );
		}
	}
	const probe = ( f ) => Number( execFileSync( 'ffprobe', [ '-v', 'error', '-show_entries', 'format=duration', '-of', 'csv=p=0', f ], { encoding: 'utf8' } ).trim() );
	let take = 0;
	hits
		.map( ( h ) => ( { ...h, t: timeIn( h.scene, h.line, h.at ) + 1 / 30 } ) ) // sound one frame after picture
		.sort( ( a, b ) => a.t - b.t )
		.forEach( ( h, i ) => {
			const name = h.effect === 'click' ? ( take++ % 2 ? 'click-b' : 'click-a' ) : h.effect;
			const src = `assets/audio/sound/${ name }.mp3`;
			sfx.push( `      <audio id="sfx-${ i }" class="clip" src="${ src }" data-start="${ round( h.t ) }" data-duration="${ round( probe( rel( src ) ) ) }" data-track-index="3" data-volume="${ h.volume ?? sound.clickVolume }"></audio>` );
		} );
	const M = sound.music;
	const mSrc = `assets/audio/sound/${ M.id }.mp3`;
	if ( fs.existsSync( rel( mSrc ) ) ) {
		const mLen = probe( rel( mSrc ) );
		const want = total - ( scenes[ M.startScene ].start + M.startOffset );
		// Trim the head, never the tail: the track's own ending lands on the last frame.
		const mediaStart = Math.max( 0, mLen - want );
		sfx.push( `      <audio id="music-${ M.id }" class="clip" src="${ mSrc }" data-start="${ round( total - Math.min( want, mLen ) ) }" data-duration="${ round( Math.min( want, mLen ) ) }" data-media-start="${ round( mediaStart ) }" data-track-index="4" data-volume="${ M.volume }" data-fade-in="${ M.fadeIn }" data-fade-out="${ M.fadeOut }"></audio>` );
	}
}

const hosts = spec.scenes
	.map( ( s ) => {
		const { start, duration } = scenes[ s.id ];
		return `      <div id="${ s.id }" data-composition-id="${ s.id }" data-composition-src="compositions/${ s.id }.html" data-start="${ start }" data-duration="${ duration }" data-track-index="1" data-track-kind="graphics" data-width="1920" data-height="1080"></div>`;
	} )
	.join( '\n' );
const audio = Object.entries( lines )
	.map(
		( [ id, l ] ) =>
			`      <audio id="vo-${ id }" class="clip" src="${ l.src }" data-start="${ l.absStart }" data-duration="${ l.duration }" data-track-index="2" data-volume="1"></audio>`
	)
	.join( '\n' );

const template = fs.readFileSync( rel( 'scripts/index.template.html' ), 'utf8' );
fs.writeFileSync(
	rel( 'index.html' ),
	template
		.replace( '{{GENERATED}}', 'Generated by scripts/build.mjs from index.template.html. Edit the template.' )
		.replaceAll( '{{TOTAL}}', String( total ) )
		.replace( '{{SCENES}}', hosts )
		.replace( '{{NARRATION}}', audio + ( sfx.length ? '\n' + sfx.join( '\n' ) : '' ) )
);

console.log( `total ${ total }s` );
for ( const [ id, s ] of Object.entries( scenes ) ) {
	console.log( `  ${ id.padEnd( 10 ) } ${ s.start.toFixed( 2 ).padStart( 6 ) } +${ s.duration.toFixed( 2 ) }` );
}

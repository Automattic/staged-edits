/**
 * The one schedule value the row and the staged notice both read.
 *
 * `context()` is a snapshot the server attached to the page load; it never
 * changes underneath the editor, so nothing that reads it directly notices
 * when `ScheduleRow` schedules, changes, or clears a publish time in this
 * same session. Both surfaces need the live value instead of that snapshot --
 * the row already tracks it locally, and `StagedNotices` needs it too, so it
 * is lifted here once rather than duplicated.
 */

import {
	createContext,
	useContext,
	useEffect,
	useState,
} from '@wordpress/element';

import { context } from './context';

const ScheduleContext = createContext( null );

/**
 * The event announcing that the schedule changed in this session.
 */
export const SCHEDULE_CHANGED = 'staged-edits-schedule-changed';

/**
 * Whether a publish time is set right now, for code that is not a component.
 *
 * The primary button's label is kept right by `relabel.js`, which is plain
 * DOM code watching core's header and cannot read a React context. It needs
 * the one fact this holds: whether pressing the button would publish ahead of
 * a schedule. Seeded from the page-load context so it is right before the
 * provider has mounted, and kept in step by the provider afterwards.
 */
let scheduledNow = !! context().scheduledFor;

/**
 * Whether the staged copy currently has a publish time set.
 *
 * @return {boolean} True while a schedule is set.
 */
export function isScheduled() {
	return scheduledNow;
}

/**
 * Wraps the plugin's rendered surfaces in the shared schedule state.
 *
 * Initialized from the page-load context, same as `ScheduleRow` was on its
 * own before this existed -- only where that state then lives has moved.
 *
 * @param {Object}          props          Props.
 * @param {React.ReactNode} props.children The wrapped surfaces.
 * @return {React.ReactNode} The provider.
 */
export function ScheduleProvider( { children } ) {
	const ctx = context();

	const [ schedule, setSchedule ] = useState( () => ( {
		scheduledFor: ctx.scheduledFor || '',
		scheduledForLabel: ctx.scheduledForLabel || '',

		// Held here too: a successful schedule clears the recorded refusal
		// server-side (`Scheduled_Publish::schedule()`), so the notices that
		// read it need to see that happen without a reload.
		scheduleRefused: ctx.scheduleRefused || null,
	} ) );

	// Mirrored out of React for `isScheduled()`, and announced, because the
	// label that depends on it lives on a button core renders: nothing about
	// this state changing touches the header or the data store that
	// `relabel.js` already watches.
	useEffect( () => {
		scheduledNow = !! schedule.scheduledFor;

		window.dispatchEvent( new window.CustomEvent( SCHEDULE_CHANGED ) );
	}, [ schedule.scheduledFor ] );

	return (
		<ScheduleContext.Provider value={ { schedule, setSchedule } }>
			{ children }
		</ScheduleContext.Provider>
	);
}

/**
 * Reads and writes the shared schedule value.
 *
 * @return {{schedule: Object, setSchedule: (schedule: Object) => void}} The current value and
 *                                                      its setter.
 */
export function useSchedule() {
	return useContext( ScheduleContext );
}

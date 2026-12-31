import { h } from 'preact';

const paths = {
	search: 'M3 10.5a7.5 7.5 0 1015 0 7.5 7.5 0 10-15 0M16 16l5 5',
	file: 'M14 2H6Q4 2 4 4V20Q4 22 6 22H18Q20 22 20 20V8ZM14 2V8H20M8 12h8m-8 4h6',
	close: 'M6 6l12 12M18 6 6 18',
	right: 'M9 6l6 6-6 6',
	arrow: 'M3 12h18M14 5l7 7-7 7',
	back: 'M21 12H3M10 5l-7 7 7 7',
	out: 'M6 18 18 6M7 6h11v11',
	expand: 'M9 4H4v5m11-5h5v5M4 15v5h5m11-5v5h-5',
	chat: 'M21 11.6A9 9 0 017.5 19.5L3 21l1.5-4.5A9 9 0 1121 11.6ZM8 10h8m-8 4h5',
	mail: 'M3 5h18v14H3ZM3 6l9 7 9-7',
	plus: 'M4 12h16M12 4v16',
	minus: 'M4 12h16'
};

export function icon( name, size = 17 ) {
	return h( 'svg', {
		width: size, height: size, viewBox: '0 0 24 24', fill: 'none', stroke: 'currentColor',
		'stroke-width': 1.7, 'stroke-linecap': 'round', 'stroke-linejoin': 'round', 'aria-hidden': true
	}, h( 'path', { d: paths[ name ] } ) );
}

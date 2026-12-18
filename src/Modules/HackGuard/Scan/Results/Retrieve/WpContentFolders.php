<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Results\Retrieve;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages\ScanResultsDisplayOptions;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Controller\Afs;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Services\Services;

/**
 * Only used by the open WP Content results table and its folder action.
 * @phpstan-type FolderChoice array{key:string,label:string,direct:bool,can_ignore:bool,types:array<string,int>,count:int}
 */
final class WpContentFolders {
	use PluginControllerConsumer;

	private const EXTENSION = "LOWER(SUBSTRING_INDEX(SUBSTRING_INDEX(ri.item_id,'/',-1),'.',-1))";

	/** @var array<string,string> */
	private array $roots;
	private string $folder;
	private string $extension;

	public function __construct( string $folder, string $extension ) {
		if ( $folder !== '' && !\preg_match( '/^(?:[a-f0-9]{2})+$/D', $folder ) ) {
			throw new \InvalidArgumentException( __( 'Invalid folder filter.', 'wp-simple-firewall' ) );
		}
		if ( $extension !== '' && !\preg_match( '/^[a-z0-9_-]+$/D', $extension ) ) {
			throw new \InvalidArgumentException( __( 'Invalid file type.', 'wp-simple-firewall' ) );
		}
		$this->folder = $folder;
		$this->extension = $extension;

		$custom = Services::WpFs()->getPathRelativeToAbsPath( \trailingslashit( WP_CONTENT_DIR ) );
		$this->roots = \array_unique( [ 'content' => $custom, 'default' => 'wp-content/' ] );
		// Nested content roots belong to the more specific root.
		\uasort( $this->roots, static fn( $a, $b ) => \strlen( $b ) <=> \strlen( $a ) );
	}

	/**
	 * Group by the first directory below the content root. A file directly in that
	 * root has an empty folder name. Never send the server's absolute path to the UI.
	 */
	private function folderSql() :string {
		$cases = [];
		foreach ( $this->roots as $key => $path ) {
			$length = \strlen( $path );
			$relative = 'SUBSTRING(CAST(ri.item_id AS BINARY),'.( $length + 1 ).')';
			$match = $length === 0 ? '1' : "LEFT(CAST(ri.item_id AS BINARY),$length)=0x".\bin2hex( $path );
			$cases[] = "WHEN $match THEN CONCAT('$key/', IF(INSTR($relative,'/'),SUBSTRING_INDEX($relative,'/',1),''))";
		}
		return 'CASE '.\implode( ' ', $cases )." ELSE 'other' END";
	}

	/** @return list<string> */
	public function filters() :array {
		$filters = [];
		if ( $this->folder !== '' ) {
			$filters[] = '('.$this->folderSql().')=0x'.$this->folder;
		}
		if ( $this->extension !== '' ) {
			$filters[] = self::EXTENSION."='$this->extension'";
		}
		return $filters;
	}

	private function allowsIgnore( array $options ) :bool {
		return $options === ( new ScanResultsDisplayOptions() )->activeOnly()
			   && self::con()->comps->scans->AFS()->isScanEnabledWpContent();
	}

	/**
	 * The empty key is the All folders choice. Build its totals from the same
	 * grouped rows, including when a file type is selected across folders.
	 * @return array{choices:list<FolderChoice>,count:int}
	 */
	public function summary( array $options ) :array {
		$wheres = ( new LatestScanResultWheresBuilder( false, true ) )->forResultsDisplayWithOptions( Afs::SCAN_SLUG, $options );
		$rows = $this->select( $this->folderSql().' AS folder_key, '.self::EXTENSION.' AS extension, COUNT(*) AS total',
			$wheres, 'GROUP BY folder_key, extension' );
		$canIgnore = $this->allowsIgnore( $options );
		$all = [
			'key'        => '',
			'label'      => __( 'All folders', 'wp-simple-firewall' ),
			'direct'     => false,
			'can_ignore' => false,
			'types'      => [],
			'count'      => 0,
		];
		$folders = [];
		foreach ( $rows as $row ) {
			$key = \bin2hex( $row[ 'folder_key' ] );
			if ( !isset( $folders[ $key ] ) ) {
				[ $root, $name ] = \explode( '/', $row[ 'folder_key' ].'/' );
				$label = $root === 'default' ? 'wp-content' : __( 'WP Content', 'wp-simple-firewall' );
				if ( $root === 'other' ) {
					$label = __( 'Other paths', 'wp-simple-firewall' );
				}
				elseif ( $name === '' ) {
					/* translators: Scan results filter for files in the folder itself, excluding subfolders. %s: folder label, such as wp-content. */
					$label = \sprintf( __( 'Directly in %s', 'wp-simple-firewall' ), $label );
				}
				else {
					$label = ( \count( $this->roots ) > 1 ? $label.'/' : '' ).$name.'/';
				}
				$folders[ $key ] = [
					'key'        => $key,
					'label'      => $label,
					'direct'     => $name === '',
					'can_ignore' => $canIgnore && $root !== 'other',
					'types'      => [],
					'count'      => 0,
				];
			}
			$ext = $row[ 'extension' ];
			$count = (int)$row[ 'total' ];
			$folders[ $key ][ 'count' ] += $count;
			$folders[ $key ][ 'types' ][ $ext ] = $count;
			$all[ 'count' ] += $count;
			$all[ 'types' ][ $ext ] = ( $all[ 'types' ][ $ext ] ?? 0 ) + $count;
		}
		$selected = $this->folder === '' ? $all : ( $folders[ $this->folder ] ?? null );
		$count = $this->extension === '' ? ( $selected[ 'count' ] ?? 0 ) : ( $selected[ 'types' ][ $this->extension ] ?? 0 );
		\usort( $folders, static fn( $a, $b ) => $b[ 'count' ] <=> $a[ 'count' ] ?: \strcmp( $a[ 'label' ], $b[ 'label' ] ) );
		return [ 'choices' => \array_merge( [ $all ], $folders ), 'count' => $count ];
	}

	/**
	 * Only on explicit bulk action. Keep IDs server-side and bind the confirmation
	 * to the same results even when a rescan replaces one file with another.
	 * @return array{ids:list<int>,token:string}
	 */
	public function selection( array $options ) :array {
		if ( !$this->allowsIgnore( $options ) || $this->folder === '' || $this->folder === \bin2hex( 'other' ) ) {
			throw new \InvalidArgumentException( __( 'Select a WP Content folder.', 'wp-simple-firewall' ) );
		}
		$wheres = ( new LatestScanResultWheresBuilder( false, true ) )->forActiveProblems( Afs::SCAN_SLUG );
		$rows = $this->select( 'ri.id, ri.updated_at, ri.last_seen_at',
			\array_merge( $wheres, $this->filters() ), 'ORDER BY ri.id' );
		$hash = \hash_init( 'sha256' );
		$ids = [];
		foreach ( $rows as $row ) {
			$ids[] = (int)$row[ 'id' ];
			\hash_update( $hash, \implode( ':', $row )."\n" );
		}
		return [ 'ids' => $ids, 'token' => \hash_final( $hash ) ];
	}

	private function select( string $columns, array $wheres, string $suffix ) :array {
		$table = self::con()->db_con->scan_result_items->getTable();
		$wheres[] = WpContentFindings::reviewOnly();
		return Services::WpDb()->selectCustom(
			"SELECT $columns FROM $table AS ri WHERE ".\implode( ' AND ', $wheres ).' '.$suffix
		);
	}
}

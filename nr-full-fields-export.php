<?php

/*
Plugin Name: NR Full Fields Export
Plugin URI: http://URI_Of_Page_Describing_Plugin_and_Updates
Description: Exports all page data (H1, Title Tags, Metadata, site structure, and custom fields) to CSV directly from the admin GUI - no terminal/WP-CLI step required.
Version: 1.35
Author: NativeRank
Author URI: https://www.nativerank.com
License: A "Slug" license name e.g. GPL2
*/


const NR_FULL_EXPORT_FOLDER = WP_CONTENT_DIR . '/uploads/nr-full-exports/';
define( 'NR_FULL_EXPORT_URL', content_url( '/uploads/nr-full-exports' ) );

// Placeholder domain for the content-only export's "url" column. The nativerank-seo-wp
// importer only ever extracts the path via parse_url() and discards the domain, so this
// never needs to be a real/production domain.
const NR_FULL_CONTENT_EXPORT_DOMAIN = 'https://www.site-domain.com';
require 'lib/plugin-update-checker/plugin-update-checker.php';

add_action( 'plugins_loaded', function () {
	\YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker(
		'https://github.com/NativeRank/nr-full-fields-export/',
		__FILE__,
		'nr-full-fields-export'
	);
} );

class NR_FULL_EXPORTER {

	const BATCH_SIZE = 500;

	public $progress;

	private function getMetaValueFromKey( $meta_key = '', $values = [] ) {
		return ( isset( $values[ $meta_key ] ) && is_array( $values[ $meta_key ] ) ) ? ( isset( $values[ $meta_key ][0] ) ? $values[ $meta_key ][0] : '' ) : '';
	}

	private function startProgress( $label, $count ) {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return \WP_CLI\Utils\make_progress_bar( $label, $count );
		}

		return null;
	}

	private function openCsvFile( $csvFile ) {
		$uploads_dir = trailingslashit( wp_upload_dir()['basedir'] ) . 'nr-full-exports/';
		wp_mkdir_p( $uploads_dir );

		$fileHandle = fopen( $uploads_dir . $csvFile, "w" );

		if ( $fileHandle === false ) {
			die( "Error: Cannot open the file for writing." );
		}

		fwrite( $fileHandle, chr( 239 ) . chr( 187 ) . chr( 191 ) );

		return $fileHandle;
	}

	private function writeCsvRow( $fileHandle, $row ) {
		$cleanRow = array_map( function ( $field ) {

			$field = mb_convert_encoding( $field, 'UTF-8', 'auto' );
			$field = str_replace( [ "\r", "\n" ], ' ', $field );
			// Escape double quotes (CSV requires "" for a quote inside a quoted string)
			$field = str_replace( '"', '""', $field );

			// Manually wrap fields in double quotes
			return "\"$field\"";

		}, $row );

		fputs( $fileHandle, implode( ",", $cleanRow ) . PHP_EOL );
	}

	private function finalizeCsvFile( $fileHandle, $csvFile ) {
		fclose( $fileHandle );

		return [
			'url'  => trailingslashit( wp_upload_dir()['baseurl'] ) . 'nr-full-exports/' . $csvFile,
			'path' => NR_FULL_EXPORT_FOLDER . $csvFile
		];
	}

	private function countPublishedPages() {
		global $wpdb;

		return (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM $wpdb->posts WHERE post_type = 'page' AND post_status = 'publish'"
		);
	}

	// Streams rows straight to the CSV file in fixed-size batches (ordered by ID at the query
	// level, so no post-hoc sort is needed) instead of holding every page's full data - including
	// post_content - in memory simultaneously. clean_post_cache() after each page releases its
	// cache entries once we're done with it, so the object/meta cache stays bounded to roughly
	// one batch instead of growing across the whole run, without suspending cache addition
	// outright (which would also defeat the reuse between get_field()/get_post_custom() below).
	private function processAllPages( $includeContent, $csvFile ) {

		$fieldOption = get_option( 'nativerank_seo_1055__cf_fields', [] );
		$CF_KEYS     = array_keys( $fieldOption );

		global $wpdb;

		$result = $wpdb->get_results( $wpdb->prepare(
			"SELECT DISTINCT meta_key FROM $wpdb->postmeta WHERE meta_key LIKE 'attr:%'"
		), ARRAY_A );

		if ( ! empty( $result ) ) {
			$result = array_map( function ( $field ) {
				return $field['meta_key'];
			}, $result );
		}

		$titles = array_merge( array(
			'id',
			'label',
			'h1',
			'title_tag',
			'meta_description',
			'parent_page',
			'slug',
			'content',
			'template',
			'page_type',
			'featured_image',
			'body_images'
		), $result, $CF_KEYS );

		$this->progress = $this->startProgress( 'Gathering Pages', $this->countPublishedPages() );

		$fileHandle = $this->openCsvFile( $csvFile );
		fputcsv( $fileHandle, $titles );

		$offset = 0;

		do {
			$pages = get_pages( array(
				'hierarchical' => 0,
				'sort_column'  => 'ID',
				'sort_order'   => 'ASC',
				'number'       => self::BATCH_SIZE,
				'offset'       => $offset,
			) );

			foreach ( $pages as $page ) {

				$bodyImages = get_field( 'body_images', $page->ID );

				if ( is_array( $bodyImages ) ) {
					$bodyImages = array_map( function ( $i ) {
						if ( isset( $i['images']['ID'] ) ) {
							return $i['images']['ID'];
						}

						if ( isset( $i['image']['ID'] ) ) {
							return $i['image']['ID'];
						}

						return null;
					}, $bodyImages );

					$bodyImages = implode( '|', array_filter( $bodyImages ) );
				}

				$keys      = get_post_custom( $page->ID );
				$parentUri = get_page_uri( $page->post_parent );
				$row       = array(
					$page->ID,
					$page->post_title,
					$this->getMetaValueFromKey( 'NR - H1', $keys ),
					$this->getMetaValueFromKey( '_yoast_wpseo_title', $keys ),
					$this->getMetaValueFromKey( '_yoast_wpseo_metadesc', $keys ),
					$parentUri ? $parentUri : 0,
					$page->post_name,
					$includeContent ? wp_slash( $page->post_content ) : '',
					get_page_template_slug( $page->ID ),
					$this->getMetaValueFromKey( 'nr_page_type', $keys ),
					get_post_thumbnail_id( $page->ID ),
					$bodyImages
				);

				if ( ! empty( $result ) ) {
					foreach ( $result as $meta_key ) {
						$row[] = $this->getMetaValueFromKey( $meta_key, $keys );
					}
				}

				if ( ! empty( $fieldOption ) ) {
					foreach ( $fieldOption as $clean_cf_key ) {
						$row[] = $this->getMetaValueFromKey( $clean_cf_key, $keys );
					}
				}

				$this->writeCsvRow( $fileHandle, $row );

				// Releases this page's post/postmeta cache entries now that we're done with it,
				// so the object cache stays bounded to roughly one batch instead of growing across
				// the whole run - without suspending cache addition outright, which would also
				// defeat the reuse between get_field()/get_post_custom() above and cost far more
				// in extra queries than it saves in memory.
				clean_post_cache( $page->ID );

				if ( $this->progress ) {
					$this->progress->tick();
				}
			}

			$offset += self::BATCH_SIZE;
		} while ( count( $pages ) === self::BATCH_SIZE );

		if ( $this->progress ) {
			$this->progress->finish();
		}

		return $this->finalizeCsvFile( $fileHandle, $csvFile );
	}

	public function exportPages( $csvFile ) {
		return $this->processAllPages( true, $csvFile );
	}

	public function exportFieldsOnly( $csvFile ) {
		return $this->processAllPages( false, $csvFile );
	}

	// Walks a page's ancestor chain using a preloaded id => [parent, slug] map instead of
	// get_page_uri()'s per-ancestor DB lookups, so computing every page's full hierarchical path
	// up front (for sorting) costs one bulk query total, not one query per ancestor per page.
	private function buildPageUri( $pageId, $pagesById ) {
		$segments = array();
		$current  = $pageId;
		$seen     = array();

		while ( $current && isset( $pagesById[ $current ] ) && ! isset( $seen[ $current ] ) ) {
			$seen[ $current ] = true;
			$segments[]       = $pagesById[ $current ]['slug'];
			$current          = $pagesById[ $current ]['parent'];
		}

		return implode( '/', array_reverse( $segments ) );
	}

	// Two-pass: first builds a lightweight id => url index (no post_content involved) and sorts
	// that, then fetches and writes content in small batches in that already-sorted order - so
	// the final CSV is alphabetical by url exactly as before, without ever holding every page's
	// content in memory at once.
	private function processContentOnlyPages( $csvFile ) {

		global $wpdb;

		$pageRows = $wpdb->get_results(
			"SELECT ID, post_parent, post_name FROM $wpdb->posts WHERE post_type = 'page' AND post_status = 'publish'"
		);

		$pagesById = array();
		foreach ( $pageRows as $row ) {
			$pagesById[ (int) $row->ID ] = array(
				'parent' => (int) $row->post_parent,
				'slug'   => $row->post_name,
			);
		}

		$urlIndex = array();
		foreach ( $pagesById as $id => $data ) {
			$urlIndex[] = array(
				'id'  => $id,
				'url' => trailingslashit( NR_FULL_CONTENT_EXPORT_DOMAIN . '/' . $this->buildPageUri( $id, $pagesById ) ),
			);
		}

		usort( $urlIndex, function ( $a, $b ) {
			return strcasecmp( $a['url'], $b['url'] );
		} );

		$this->progress = $this->startProgress( 'Gathering Content', count( $urlIndex ) );

		$fileHandle = $this->openCsvFile( $csvFile );
		fputcsv( $fileHandle, array( 'url', 'content' ) );

		foreach ( array_chunk( $urlIndex, self::BATCH_SIZE ) as $batch ) {
			$ids = wp_list_pluck( $batch, 'id' );

			$posts = get_posts( array(
				'post_type'              => 'page',
				'post__in'               => $ids,
				'orderby'                => 'post__in',
				'numberposts'            => count( $ids ),
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			) );

			$postsById = array();
			foreach ( $posts as $post ) {
				$postsById[ $post->ID ] = $post;
			}

			foreach ( $batch as $entry ) {
				$post    = isset( $postsById[ $entry['id'] ] ) ? $postsById[ $entry['id'] ] : null;
				$content = $post ? wp_slash( $post->post_content ) : '';

				$this->writeCsvRow( $fileHandle, array( $entry['url'], $content ) );

				if ( $post ) {
					clean_post_cache( $post->ID );
				}

				if ( $this->progress ) {
					$this->progress->tick();
				}
			}
		}

		if ( $this->progress ) {
			$this->progress->finish();
		}

		return $this->finalizeCsvFile( $fileHandle, $csvFile );
	}

	public function exportContentOnly( $csvFile ) {
		return $this->processContentOnlyPages( $csvFile );
	}

}


if ( defined( 'WP_CLI' ) && WP_CLI ) {

	WP_CLI::add_command( 'nr-full-export-all', function () {
		WP_CLI::log( 'Starting Export' );
		$path = run_nr_full_export();
		WP_CLI::success( "Exported to {$path['url']}" );
		WP_CLI::success( "Exported to {$path['path']}" );
	} );

	WP_CLI::add_command( 'nr-full-export-content', function () {
		WP_CLI::log( 'Starting Content-Only Export' );
		$path = run_nr_full_content_export();
		WP_CLI::success( "Exported to {$path['url']}" );
		WP_CLI::success( "Exported to {$path['path']}" );
	} );

	WP_CLI::add_command( 'nr-fields-no-content-export', function () {
		WP_CLI::log( 'Starting Fields - No Content Export' );
		$path = run_nr_full_fields_only_export();
		WP_CLI::success( "Exported to {$path['url']}" );
		WP_CLI::success( "Exported to {$path['path']}" );
	} );
}


// Runs the export and writes the CSV. Shared by the WP-CLI command and the admin-post handler below.
function run_nr_full_export() {
	date_default_timezone_set( 'America/Denver' );
	$time = date( 'm_d_Y_h-i-s_a', time() );

	return ( new NR_FULL_EXPORTER() )->exportPages( "full-seo-export-$time.csv" );
}


// Runs the content-only export and writes the CSV. Shared by the WP-CLI command and the admin-post handler below.
function run_nr_full_content_export() {
	date_default_timezone_set( 'America/Denver' );
	$time = date( 'm_d_Y_h-i-s_a', time() );

	return ( new NR_FULL_EXPORTER() )->exportContentOnly( "content-only-export-$time.csv" );
}


// Runs the fields-only (everything except content) export and writes the CSV. Shared by the
// WP-CLI command and the admin-post handler below.
function run_nr_full_fields_only_export() {
	date_default_timezone_set( 'America/Denver' );
	$time = date( 'm_d_Y_h-i-s_a', time() );

	return ( new NR_FULL_EXPORTER() )->exportFieldsOnly( "fields-no-content-export-$time.csv" );
}


// Add Admin Menu
add_action( 'admin_menu', function () {
	add_menu_page( 'NR Full Export', 'NR Full Export', 'manage_options', 'nr-full-export', 'nr_full_export_page' );
} );


// Handles the "Run Export" button: runs the export in-process, then redirects back to the admin page.
add_action( 'admin_post_nr_full_run_export', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Unauthorized', 403 );
	}
	check_admin_referer( 'nr_full_run_export' );

	@set_time_limit( 0 );
	run_nr_full_export();

	wp_safe_redirect( add_query_arg( 'nr_full_export', 'done', admin_url( 'admin.php?page=nr-full-export' ) ) );
	exit;
} );

// Handles the "Run Content-Only Export" button: runs the content-only export in-process, then redirects back.
add_action( 'admin_post_nr_full_run_content_export', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Unauthorized', 403 );
	}
	check_admin_referer( 'nr_full_run_content_export' );

	@set_time_limit( 0 );
	run_nr_full_content_export();

	wp_safe_redirect( add_query_arg( 'nr_full_content_export', 'done', admin_url( 'admin.php?page=nr-full-export' ) ) );
	exit;
} );

// Handles the "Run Fields - No Content Export" button: runs the fields-only export in-process, then redirects back.
add_action( 'admin_post_nr_full_run_fields_only_export', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Unauthorized', 403 );
	}
	check_admin_referer( 'nr_full_run_fields_only_export' );

	@set_time_limit( 0 );
	run_nr_full_fields_only_export();

	wp_safe_redirect( add_query_arg( 'nr_full_fields_only_export', 'done', admin_url( 'admin.php?page=nr-full-export' ) ) );
	exit;
} );

// Handles the "Purge Old Exports" button: deletes existing export files, then redirects back.
add_action( 'admin_post_nr_full_purge_export', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Unauthorized', 403 );
	}
	check_admin_referer( 'nr_full_purge_export' );

	$fileCount = nr_full_purge_files();

	wp_safe_redirect( add_query_arg( 'nr_full_purged', $fileCount, admin_url( 'admin.php?page=nr-full-export' ) ) );
	exit;
} );


// Function to List Files in Export Folder
function nr_full_list_export_files() {
	$folder = NR_FULL_EXPORT_FOLDER;

	if ( ! is_dir( $folder ) ) {
		mkdir( $folder, 0755, true );
	}

	$files = array_diff( scandir( $folder ), [ '.', '..' ] );

	// Sort by file modification time (latest first)
	usort( $files, function ( $a, $b ) use ( $folder ) {
		return filemtime( $folder . '/' . $b ) - filemtime( $folder . '/' . $a );
	} );

	return $files;
}


function nr_full_human_filesize( $bytes, $decimals = 2 ) {
	$sz     = 'BKMGTP';
	$factor = floor( ( strlen( $bytes ) - 1 ) / 3 );

	return sprintf( "%.{$decimals}f", $bytes / pow( 1024, $factor ) ) . @$sz[ isset( $factor ) ? $factor : 2 ];
}


function nr_full_purge_files() {
	$filesDeleted = [];
	$files        = glob( NR_FULL_EXPORT_FOLDER . "*" ); // get all file names
	foreach ( $files as $file ) { // iterate files
		if ( is_file( $file ) ) {
			$filesDeleted[] = unlink( $file ); // delete file
		}
	}

	return count( array_filter( $filesDeleted, function ( $res ) {
		return ! empty( $res );
	} ) );
}

function nr_full_export_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	if ( isset( $_GET['nr_full_export'] ) && $_GET['nr_full_export'] === 'done' ) {
		echo "<div class='updated'><p><strong>Export complete.</strong></p></div>";
	}

	if ( isset( $_GET['nr_full_purged'] ) ) {
		$fileCount = intval( $_GET['nr_full_purged'] );
		echo "<div class='notice notice-warning'><p><strong>$fileCount</strong> Files Deleted</p></div>";
	}

	if ( isset( $_GET['nr_full_content_export'] ) && $_GET['nr_full_content_export'] === 'done' ) {
		echo "<div class='updated'><p><strong>Content-only export complete.</strong></p></div>";
	}

	if ( isset( $_GET['nr_full_fields_only_export'] ) && $_GET['nr_full_fields_only_export'] === 'done' ) {
		echo "<div class='updated'><p><strong>Fields-only export complete.</strong></p></div>";
	}

	// List Available Files
	$files = nr_full_list_export_files();

	?>
    <div class="wrap">
        <h1>NR Full Site Structure & Custom Fields Export</h1>

        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block">
			<?php wp_nonce_field( 'nr_full_run_export' ); ?>
            <input type="hidden" name="action" value="nr_full_run_export">
            <button type="submit" class="button button-primary">Run Full Export</button>
        </form>

        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block">
			<?php wp_nonce_field( 'nr_full_run_fields_only_export' ); ?>
            <input type="hidden" name="action" value="nr_full_run_fields_only_export">
            <button type="submit" class="button button-primary">Run Fields - No Content Export</button>
        </form>

        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block">
			<?php wp_nonce_field( 'nr_full_run_content_export' ); ?>
            <input type="hidden" name="action" value="nr_full_run_content_export">
            <button type="submit" class="button button-primary">Run Content-Only Export</button>
        </form>

        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block">
			<?php wp_nonce_field( 'nr_full_purge_export' ); ?>
            <input type="hidden" name="action" value="nr_full_purge_export">
            <button type="submit" class="button button-delete" onclick="return confirm('Delete all existing export files?');">Purge Old Exports</button>
        </form>

        <h2>CLI Commands</h2>
        <p>All exports are also available via WP-CLI, for scripting or scheduled runs.</p>
        <p><strong>CLI SSH (Kinsta credentials) &gt; cd public:</strong></p>
        <ul>
            <li><code>wp nr-full-export-all</code> &mdash; runs the full fields export (same as "Run Full Export" above).</li>
            <li><code>wp nr-fields-no-content-export</code> &mdash; runs the same columns as the full export, but with the content column values left empty (same as "Run Fields - No Content Export" above).</li>
            <li><code>wp nr-full-export-content</code> &mdash; runs the content-only export (same as "Run Content-Only Export" above).</li>
        </ul>

        <h2>Available Files in Exports Folder</h2>
        <ul>
			<?php
			if ( ! empty( $files ) ) {
				foreach ( $files as $file ) {
					$file_url = NR_FULL_EXPORT_URL . '/' . $file;
					echo "<li><a href='" . esc_url( $file_url ) . "' download='" . esc_attr( $file ) . "'>" . esc_html( $file ) . "</a> (" . nr_full_human_filesize( filesize( NR_FULL_EXPORT_FOLDER . $file ) ) . ")</li>";
				}
			} else {
				echo "<li>No files found.</li>";
			}
			?>
        </ul>
    </div>
	<?php
}

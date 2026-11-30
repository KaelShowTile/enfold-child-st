<?php
if ( ! defined( 'ABSPATH' ) ) {
    die();
}

/**
 * Template Name: Import Tile Color
 *
 * Temporary admin-only page template to bulk import ACF tile_color
 * values from a CSV file into tile / private-tile posts.
 */

// Restrict access strictly to administrators
if ( ! is_user_logged_in() || ! current_user_can( 'manage_options' ) ) {
    status_header( 403 );
    wp_die(
        '<h1>403 Forbidden</h1><p>Only site administrators can access this import tool.</p>',
        'Access Denied',
        array( 'response' => 403 )
    );
}

/**
 * Resolve the ACF field key for tile_color if registered in ACF.
 *
 * @return string ACF field key if found, otherwise 'tile_color'.
 */
function st_color_import_resolve_field_key() {
    if ( function_exists( 'acf_get_field' ) ) {
        $field = acf_get_field( 'tile_color' );
        if ( is_array( $field ) && ! empty( $field['key'] ) ) {
            return $field['key'];
        }
    }
    return 'tile_color';
}

/**
 * Process an uploaded CSV file and update ACF tile_color values.
 *
 * @param string $csv_path           Path to uploaded CSV file.
 * @param bool   $dry_run            If true, do not modify the database.
 * @param bool   $overwrite_existing If false, skip rows that already have a non-empty tile_color.
 * @return array|WP_Error Report summary and row-level logs.
 */
function st_color_import_process_csv( $csv_path, $dry_run = true, $overwrite_existing = true ) {
    if ( ! file_exists( $csv_path ) || ! is_readable( $csv_path ) ) {
        return new WP_Error( 'file_unreadable', 'Uploaded CSV file could not be read.' );
    }

    @set_time_limit( 300 );

    $handle = fopen( $csv_path, 'r' );
    if ( ! $handle ) {
        return new WP_Error( 'file_open_failed', 'Failed to open CSV file.' );
    }

    // Read header row
    $header = fgetcsv( $handle );
    if ( ! $header || ! is_array( $header ) ) {
        fclose( $handle );
        return new WP_Error( 'empty_csv', 'CSV file is empty or invalid.' );
    }

    // Remove UTF-8 BOM from first header cell if present
    $header[0] = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $header[0] );

    // Map normalized column names to column indices
    $col_map = array();
    foreach ( $header as $idx => $col_name ) {
        $key = strtolower( trim( (string) $col_name ) );
        $col_map[ $key ] = $idx;
    }

    // Resolve required columns (supporting common aliases)
    $col_post_id = null;
    foreach ( array( 'post_id', 'product_id', 'id' ) as $alias ) {
        if ( isset( $col_map[ $alias ] ) ) {
            $col_post_id = $col_map[ $alias ];
            break;
        }
    }

    $col_tile_color = null;
    foreach ( array( 'tile_color', 'tile_colour', 'color', 'colour' ) as $alias ) {
        if ( isset( $col_map[ $alias ] ) ) {
            $col_tile_color = $col_map[ $alias ];
            break;
        }
    }

    $missing_cols = array();
    if ( $col_post_id === null ) {
        $missing_cols[] = 'post_id';
    }
    if ( $col_tile_color === null ) {
        $missing_cols[] = 'tile_color';
    }

    if ( ! empty( $missing_cols ) ) {
        fclose( $handle );
        return new WP_Error(
            'missing_columns',
            'CSV header is missing required column(s): ' . implode( ', ', $missing_cols ) . '. Found headers: ' . implode( ', ', $header )
        );
    }

    $field_key = st_color_import_resolve_field_key();

    $report = array(
        'dry_run'       => $dry_run,
        'field_key'     => $field_key,
        'total_rows'    => 0,
        'updated_count' => 0,
        'skipped_count' => 0,
        'failed_count'  => 0,
        'updated_rows'  => array(),
        'skipped_rows'  => array(),
        'failed_rows'   => array(),
    );

    $allowed_post_types = array( 'tile', 'private-tile' );
    $post_cache         = array();
    $color_cache        = array();
    $line_number        = 1; // Header is line 1

    while ( ( $row = fgetcsv( $handle ) ) !== false ) {
        $line_number++;

        // Skip completely empty lines
        if ( $row === array( null ) || count( array_filter( $row, function ( $v ) { return trim( (string) $v ) !== ''; } ) ) === 0 ) {
            continue;
        }

        $report['total_rows']++;

        $raw_post_id = isset( $row[ $col_post_id ] ) ? trim( (string) $row[ $col_post_id ] ) : '';
        $post_id     = intval( $raw_post_id );
        $tile_color  = isset( $row[ $col_tile_color ] ) ? trim( sanitize_text_field( $row[ $col_tile_color ] ) ) : '';

        $base_entry = array(
            'line'       => $line_number,
            'post_id'    => $post_id,
            'tile_color' => $tile_color,
        );

        // Skip rows with empty tile_color
        if ( $tile_color === '' ) {
            $report['skipped_count']++;
            $report['skipped_rows'][] = array_merge( $base_entry, array(
                'reason' => 'Empty tile_color value in CSV.',
            ) );
            continue;
        }

        // Validate post_id
        if ( $post_id <= 0 ) {
            $report['failed_count']++;
            $report['failed_rows'][] = array_merge( $base_entry, array(
                'reason' => 'Missing or invalid post_id.',
            ) );
            continue;
        }

        // Load and cache post object
        if ( ! array_key_exists( $post_id, $post_cache ) ) {
            $post_cache[ $post_id ] = get_post( $post_id );
        }
        $post = $post_cache[ $post_id ];

        if ( ! $post ) {
            $report['failed_count']++;
            $report['failed_rows'][] = array_merge( $base_entry, array(
                'reason' => 'Post ID does not exist in WordPress.',
            ) );
            continue;
        }

        if ( ! in_array( $post->post_type, $allowed_post_types, true ) ) {
            $report['failed_count']++;
            $report['failed_rows'][] = array_merge( $base_entry, array(
                'reason' => sprintf( 'Post type is "%s" (expected tile or private-tile).', $post->post_type ),
            ) );
            continue;
        }

        // Load and cache current tile_color value
        if ( ! array_key_exists( $post_id, $color_cache ) ) {
            $existing = function_exists( 'get_field' ) ? get_field( 'tile_color', $post_id ) : null;
            if ( $existing === null || $existing === false ) {
                $existing = get_post_meta( $post_id, 'tile_color', true );
            }
            $color_cache[ $post_id ] = trim( (string) $existing );
        }
        $existing_color = $color_cache[ $post_id ];

        // Skip if existing value is present and overwrite is disabled
        if ( ! $overwrite_existing && $existing_color !== '' ) {
            $report['skipped_count']++;
            $report['skipped_rows'][] = array_merge( $base_entry, array(
                'reason' => sprintf( 'Already has tile_color "%s" (overwrite disabled).', $existing_color ),
            ) );
            continue;
        }

        // Skip if already identical
        if ( $existing_color === $tile_color ) {
            $report['skipped_count']++;
            $report['skipped_rows'][] = array_merge( $base_entry, array(
                'reason' => sprintf( 'Already set to "%s" (no change needed).', $existing_color ),
            ) );
            continue;
        }

        // Perform database write unless Dry Run is enabled
        if ( ! $dry_run ) {
            if ( function_exists( 'update_field' ) ) {
                update_field( $field_key, $tile_color, $post_id );
            } else {
                update_post_meta( $post_id, 'tile_color', $tile_color );
            }

            if ( function_exists( 'acf_flush_value_cache' ) ) {
                acf_flush_value_cache( $post_id, 'tile_color' );
            }

            $color_cache[ $post_id ] = $tile_color;
        }

        $report['updated_count']++;
        $report['updated_rows'][] = array_merge( $base_entry, array(
            'post_title' => $post->post_title,
            'old_value'  => $existing_color,
            'new_value'  => $tile_color,
        ) );
    }

    fclose( $handle );
    return $report;
}

// Handle form submission
$import_error  = '';
$import_report = null;

if ( $_SERVER['REQUEST_METHOD'] === 'POST' && isset( $_POST['st_import_tile_color_submit'] ) ) {
    check_admin_referer( 'st_import_tile_color_action', 'st_import_tile_color_nonce' );

    $dry_run            = isset( $_POST['dry_run'] ) && $_POST['dry_run'] === '1';
    $overwrite_existing = isset( $_POST['overwrite_existing'] ) && $_POST['overwrite_existing'] === '1';

    if ( empty( $_FILES['tile_color_csv'] ) || $_FILES['tile_color_csv']['error'] !== UPLOAD_ERR_OK ) {
        $import_error = 'Please upload a valid CSV file.';
    } else {
        $file_name = sanitize_file_name( $_FILES['tile_color_csv']['name'] );
        $ext       = strtolower( pathinfo( $file_name, PATHINFO_EXTENSION ) );

        if ( $ext !== 'csv' ) {
            $import_error = 'Invalid file type. Only .csv files are accepted.';
        } else {
            $result = st_color_import_process_csv( $_FILES['tile_color_csv']['tmp_name'], $dry_run, $overwrite_existing );
            if ( is_wp_error( $result ) ) {
                $import_error = $result->get_error_message();
            } else {
                $import_report = $result;
            }
        }
    }
}

get_header();
?>

<style>
    .st-color-import-wrapper {
        max-width: 1180px;
        margin: 40px auto 70px;
        padding: 0 20px;
        font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
        color: #1d2327;
    }
    .st-color-card {
        background: #fff;
        border: 1px solid #dcdcde;
        border-radius: 8px;
        padding: 24px 28px;
        margin-bottom: 24px;
        box-shadow: 0 1px 4px rgba(0, 0, 0, 0.05);
    }
    .st-color-card h1 {
        margin: 0 0 8px;
        font-size: 26px;
        line-height: 1.3;
    }
    .st-color-card h2 {
        margin: 0 0 14px;
        font-size: 18px;
        border-bottom: 1px solid #eee;
        padding-bottom: 8px;
    }
    .st-color-subtitle {
        color: #50575e;
        margin: 0 0 20px;
        font-size: 14px;
    }
    .st-color-notice {
        padding: 12px 16px;
        border-radius: 6px;
        margin-bottom: 20px;
        font-size: 14px;
    }
    .st-color-notice-error {
        background: #fcf0f1;
        border-left: 4px solid #d63638;
        color: #8a1f11;
    }
    .st-color-notice-info {
        background: #f0f6fc;
        border-left: 4px solid #2271b1;
        color: #1d2327;
    }
    .st-color-notice-success {
        background: #edfaef;
        border-left: 4px solid #00a32a;
        color: #005c17;
    }
    .st-color-notice-warning {
        background: #fcf9e8;
        border-left: 4px solid #dba617;
        color: #6b4e00;
    }
    .st-color-form-row {
        margin-bottom: 16px;
    }
    .st-color-form-row label.st-label-block {
        display: block;
        font-weight: 600;
        margin-bottom: 6px;
        font-size: 14px;
    }
    .st-color-checkbox-group {
        display: flex;
        flex-direction: column;
        gap: 10px;
        margin: 16px 0 22px;
        padding: 14px 16px;
        background: #f6f7f7;
        border-radius: 6px;
    }
    .st-color-checkbox-group label {
        display: flex;
        align-items: center;
        gap: 8px;
        font-size: 14px;
        cursor: pointer;
        margin: 0;
    }
    .st-color-btn {
        display: inline-block;
        padding: 10px 22px;
        font-size: 14px;
        font-weight: 600;
        border-radius: 5px;
        border: 1px solid #2271b1;
        background: #2271b1;
        color: #fff !important;
        cursor: pointer;
        text-decoration: none;
    }
    .st-color-btn:hover {
        background: #135e96;
        border-color: #135e96;
    }
    .st-color-btn-secondary {
        background: #f6f7f7;
        color: #2271b1 !important;
        border-color: #2271b1;
        padding: 7px 14px;
        font-size: 13px;
    }
    .st-color-btn-secondary:hover {
        background: #f0f6fc;
    }
    .st-color-stats {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
        gap: 14px;
        margin-bottom: 24px;
    }
    .st-color-stat-box {
        background: #fff;
        border: 1px solid #dcdcde;
        border-left: 4px solid #2271b1;
        border-radius: 6px;
        padding: 14px 18px;
    }
    .st-color-stat-box.is-updated { border-left-color: #00a32a; }
    .st-color-stat-box.is-skipped { border-left-color: #dba617; }
    .st-color-stat-box.is-failed  { border-left-color: #d63638; }
    .st-color-stat-label {
        font-size: 12px;
        text-transform: uppercase;
        color: #646970;
        font-weight: 600;
    }
    .st-color-stat-num {
        font-size: 28px;
        font-weight: 700;
        margin-top: 4px;
    }
    .st-color-table-wrap {
        overflow-x: auto;
    }
    .st-color-table {
        width: 100%;
        border-collapse: collapse;
        font-size: 13px;
    }
    .st-color-table th,
    .st-color-table td {
        border: 1px solid #e2e4e7;
        padding: 8px 10px;
        text-align: left;
        vertical-align: top;
    }
    .st-color-table th {
        background: #f6f7f7;
        font-weight: 600;
        white-space: nowrap;
    }
    .st-color-table tr:nth-child(even) td {
        background: #fafafa;
    }
    .st-code-block {
        background: #f6f7f7;
        border: 1px solid #dcdcde;
        padding: 10px 14px;
        border-radius: 5px;
        font-family: Consolas, Monaco, monospace;
        font-size: 13px;
        overflow-x: auto;
        white-space: pre;
    }
</style>

<div class="container_wrap container_wrap_first main_color">
    <div class="st-color-import-wrapper">
        <div class="st-color-card">
            <h1>Import Tile Color (CSV)</h1>
            <p class="st-color-subtitle">
                Admin-only tool for importing ACF <code>tile_color</code> values into <code>tile</code> / <code>private-tile</code> posts.
            </p>

            <?php if ( $import_error !== '' ) : ?>
                <div class="st-color-notice st-color-notice-error">
                    <strong>Import Error:</strong> <?php echo esc_html( $import_error ); ?>
                </div>
            <?php endif; ?>

            <div class="st-color-notice st-color-notice-info">
                <strong>CSV Format Requirements:</strong>
                <ul style="margin:6px 0 8px 20px; list-style:disc;">
                    <li>Required columns: <code>post_id</code> (or <code>product_id</code> / <code>id</code>), <code>tile_color</code> (or <code>tile_colour</code> / <code>color</code> / <code>colour</code>)</li>
                    <li>Empty <code>tile_color</code> rows are skipped automatically.</li>
                </ul>
                <div class="st-code-block">post_id,tile_color
2005,White
392,Charcoal
1048,Warm Grey</div>
            </div>

            <form method="post" enctype="multipart/form-data">
                <?php wp_nonce_field( 'st_import_tile_color_action', 'st_import_tile_color_nonce' ); ?>

                <div class="st-color-form-row">
                    <label class="st-label-block" for="tile_color_csv">Select CSV File (.csv)</label>
                    <input type="file" id="tile_color_csv" name="tile_color_csv" accept=".csv,text/csv" required>
                </div>

                <div class="st-color-checkbox-group">
                    <label>
                        <input type="checkbox" name="dry_run" value="1" <?php echo ( ! isset( $_POST['st_import_tile_color_submit'] ) || ! empty( $_POST['dry_run'] ) ) ? 'checked' : ''; ?>>
                        <strong>Dry Run (Preview Only)</strong> — Validate rows and preview changes without modifying the database.
                    </label>
                    <label>
                        <input type="checkbox" name="overwrite_existing" value="1" <?php echo ( ! isset( $_POST['st_import_tile_color_submit'] ) || ! empty( $_POST['overwrite_existing'] ) ) ? 'checked' : ''; ?>>
                        <strong>Overwrite Existing Values</strong> — Update <code>tile_color</code> even if it already has a value. (Uncheck to only fill blank ones.)
                    </label>
                </div>

                <button type="submit" name="st_import_tile_color_submit" value="1" class="st-color-btn">
                    Upload &amp; Process CSV
                </button>
            </form>
        </div>

        <?php if ( $import_report !== null ) : ?>
            <?php if ( $import_report['dry_run'] ) : ?>
                <div class="st-color-notice st-color-notice-warning">
                    <strong>DRY RUN MODE:</strong> No database changes were saved. Review the results below, then uncheck <em>Dry Run</em> and re-upload to apply the import.
                </div>
            <?php else : ?>
                <div class="st-color-notice st-color-notice-success">
                    <strong>IMPORT COMPLETED:</strong> <?php echo intval( $import_report['updated_count'] ); ?> tile post(s) have been updated in the WordPress database.
                </div>
            <?php endif; ?>

            <div class="st-color-stats">
                <div class="st-color-stat-box">
                    <div class="st-color-stat-label">Total CSV Rows</div>
                    <div class="st-color-stat-num"><?php echo intval( $import_report['total_rows'] ); ?></div>
                </div>
                <div class="st-color-stat-box is-updated">
                    <div class="st-color-stat-label"><?php echo $import_report['dry_run'] ? 'Will Update' : 'Updated'; ?></div>
                    <div class="st-color-stat-num"><?php echo intval( $import_report['updated_count'] ); ?></div>
                </div>
                <div class="st-color-stat-box is-skipped">
                    <div class="st-color-stat-label">Skipped</div>
                    <div class="st-color-stat-num"><?php echo intval( $import_report['skipped_count'] ); ?></div>
                </div>
                <div class="st-color-stat-box is-failed">
                    <div class="st-color-stat-label">Failed</div>
                    <div class="st-color-stat-num"><?php echo intval( $import_report['failed_count'] ); ?></div>
                </div>
            </div>

            <?php if ( ! empty( $import_report['failed_rows'] ) ) : ?>
                <div class="st-color-card">
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:14px; border-bottom:1px solid #eee; padding-bottom:8px;">
                        <h2 style="margin:0; border:none; padding:0; color:#d63638;">
                            Failed Rows (<?php echo intval( $import_report['failed_count'] ); ?>)
                        </h2>
                        <button type="button" id="st-download-failed-csv" class="st-color-btn st-color-btn-secondary">
                            Download Failed Rows (CSV)
                        </button>
                    </div>
                    <div class="st-color-table-wrap">
                        <table class="st-color-table">
                            <thead>
                                <tr>
                                    <th>CSV Line</th>
                                    <th>Post ID</th>
                                    <th>Tile Color</th>
                                    <th>Failure Reason</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ( $import_report['failed_rows'] as $row ) : ?>
                                    <tr>
                                        <td><?php echo intval( $row['line'] ); ?></td>
                                        <td><?php echo intval( $row['post_id'] ); ?></td>
                                        <td><?php echo esc_html( $row['tile_color'] ); ?></td>
                                        <td style="color:#8a1f11;"><?php echo esc_html( $row['reason'] ); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <script>
                (function() {
                    var btn = document.getElementById('st-download-failed-csv');
                    if (!btn) return;
                    var failedRows = <?php echo wp_json_encode( $import_report['failed_rows'] ); ?>;
                    btn.addEventListener('click', function() {
                        var headers = ['csv_line', 'post_id', 'tile_color', 'reason'];
                        var csvEscape = function(val) {
                            var str = String(val === null || val === undefined ? '' : val);
                            return '"' + str.replace(/"/g, '""') + '"';
                        };
                        var lines = [headers.join(',')];
                        failedRows.forEach(function(r) {
                            lines.push([
                                csvEscape(r.line),
                                csvEscape(r.post_id),
                                csvEscape(r.tile_color),
                                csvEscape(r.reason)
                            ].join(','));
                        });
                        var blob = new Blob(['\uFEFF' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8;' });
                        var url = URL.createObjectURL(blob);
                        var a = document.createElement('a');
                        a.href = url;
                        a.download = 'tile-color-import-failed.csv';
                        document.body.appendChild(a);
                        a.click();
                        document.body.removeChild(a);
                        URL.revokeObjectURL(url);
                    });
                })();
                </script>
            <?php endif; ?>

            <?php if ( ! empty( $import_report['skipped_rows'] ) ) : ?>
                <div class="st-color-card">
                    <h2>Skipped Rows (<?php echo intval( $import_report['skipped_count'] ); ?>)</h2>
                    <div class="st-color-table-wrap">
                        <table class="st-color-table">
                            <thead>
                                <tr>
                                    <th>CSV Line</th>
                                    <th>Post ID</th>
                                    <th>Tile Color</th>
                                    <th>Reason</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ( $import_report['skipped_rows'] as $row ) : ?>
                                    <tr>
                                        <td><?php echo intval( $row['line'] ); ?></td>
                                        <td><?php echo intval( $row['post_id'] ); ?></td>
                                        <td><?php echo esc_html( $row['tile_color'] !== '' ? $row['tile_color'] : '(empty)' ); ?></td>
                                        <td><?php echo esc_html( $row['reason'] ); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ( ! empty( $import_report['updated_rows'] ) ) : ?>
                <div class="st-color-card">
                    <h2><?php echo $import_report['dry_run'] ? 'Preview of Changes' : 'Updated Rows'; ?> (<?php echo intval( $import_report['updated_count'] ); ?>)</h2>
                    <div class="st-color-table-wrap">
                        <table class="st-color-table">
                            <thead>
                                <tr>
                                    <th>CSV Line</th>
                                    <th>Post ID &amp; Title</th>
                                    <th>Old Tile Color</th>
                                    <th>New Tile Color</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ( $import_report['updated_rows'] as $row ) : ?>
                                    <tr>
                                        <td><?php echo intval( $row['line'] ); ?></td>
                                        <td>
                                            <strong>#<?php echo intval( $row['post_id'] ); ?></strong>
                                            <?php echo esc_html( $row['post_title'] ); ?>
                                        </td>
                                        <td><?php echo esc_html( $row['old_value'] !== '' ? $row['old_value'] : '(empty)' ); ?></td>
                                        <td><strong><?php echo esc_html( $row['new_value'] ); ?></strong></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<?php
get_footer();

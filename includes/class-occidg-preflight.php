<?php
/**
 * Media-library condition metrics and filtered attachment queries.
 *
 * @package Occidg
 */

defined( 'ABSPATH' ) || exit;

/** Read-only preflight and audit queries. */
class Occidg_Preflight {
	/**
	 * Return dashboard metrics using SQL counts rather than loading attachments.
	 *
	 * @param array $enabled_fields Fields that define completeness.
	 * @return array Condition metrics.
	 */
	public function get_metrics( $enabled_fields = array() ) {
		global $wpdb;
		$enabled = Occidg_Metadata::normalize_fields( $enabled_fields );
		if ( empty( $enabled ) ) {
			$enabled = array_keys( Occidg_Metadata::FIELDS );
		}
		sort( $enabled );
		$key    = Occidg_Database::cache_key( __FUNCTION__, array( $enabled, wp_cache_get_last_changed( 'posts' ) ) );
		$counts = wp_cache_get( $key, Occidg_Database::CACHE_GROUP );
		if ( false !== $counts ) {
			return $counts;
		}

		// Count each attachment once, even if a site has duplicate post meta rows.
		$images = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Aggregate completeness without loading all attachments.
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT p.ID) AS total,
					COUNT(DISTINCT CASE WHEN a.post_id IS NULL AND d.post_id IS NULL THEN p.ID END) AS missing_alt_text,
					COUNT(DISTINCT CASE WHEN TRIM(p.post_title) = '' THEN p.ID END) AS missing_title,
					COUNT(DISTINCT CASE WHEN TRIM(p.post_excerpt) = '' THEN p.ID END) AS missing_caption,
					COUNT(DISTINCT CASE WHEN TRIM(p.post_content) = '' THEN p.ID END) AS missing_description,
					COUNT(DISTINCT CASE WHEN (%d = 0 OR a.post_id IS NOT NULL OR d.post_id IS NOT NULL)
						AND (%d = 0 OR TRIM(p.post_title) != '')
						AND (%d = 0 OR TRIM(p.post_excerpt) != '')
						AND (%d = 0 OR TRIM(p.post_content) != '') THEN p.ID END) AS complete_enabled_fields
				FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->postmeta} a ON a.post_id = p.ID AND a.meta_key = '_wp_attachment_image_alt' AND TRIM(a.meta_value) != ''
				LEFT JOIN {$wpdb->postmeta} d ON d.post_id = p.ID AND d.meta_key = '_occ_idg_decorative' AND d.meta_value = '1'
				WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE %s AND p.post_status = 'inherit'",
				(int) in_array( 'alt_text', $enabled, true ),
				(int) in_array( 'title', $enabled, true ),
				(int) in_array( 'caption', $enabled, true ),
				(int) in_array( 'description', $enabled, true ),
				'image/%'
			),
			ARRAY_A
		);

		$flags = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Aggregate attachment flags across post statuses.
			"SELECT COUNT(DISTINCT CASE WHEN m.meta_key = '_occ_idg_last_processed' AND m.meta_value != '' THEN p.ID END) AS processed,
				COUNT(DISTINCT CASE WHEN m.meta_key = '_occ_idg_last_reviewed' AND m.meta_value != '' THEN p.ID END) AS human_reviewed,
				COUNT(DISTINCT CASE WHEN m.meta_key = '_occ_idg_review_status' AND m.meta_value = 'failed' THEN p.ID END) AS failed,
				COUNT(DISTINCT CASE WHEN m.meta_key = '_occ_idg_decorative' AND m.meta_value = '1' THEN p.ID END) AS decorative
			FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID
			WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE 'image/%'
				AND m.meta_key IN ('_occ_idg_last_processed','_occ_idg_last_reviewed','_occ_idg_review_status','_occ_idg_decorative')",
			ARRAY_A
		);

		$work = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom tables for queue and review status.
			"SELECT (SELECT COUNT(*) FROM {$wpdb->prefix}occ_idg_batch_items WHERE status IN ('queued','processing','retrying')) AS queued_processing,
				(SELECT COUNT(DISTINCT attachment_id) FROM {$wpdb->prefix}occ_idg_suggestions WHERE status = 'pending') AS pending_suggestions",
			ARRAY_A
		);

		// Keep the dashboard and CLI response complete even if a table is temporarily unavailable.
		$counts = array_merge(
			$images ? $images : array_fill_keys( array( 'total', 'missing_alt_text', 'missing_title', 'missing_caption', 'missing_description', 'complete_enabled_fields' ), 0 ),
			$flags ? $flags : array_fill_keys( array( 'processed', 'human_reviewed', 'failed', 'decorative' ), 0 ),
			$work ? $work : array_fill_keys( array( 'queued_processing', 'pending_suggestions' ), 0 )
		);
		$counts = array_map( 'intval', $counts );
		if ( $images && $flags && $work ) {
			wp_cache_set( $key, $counts, Occidg_Database::CACHE_GROUP, Occidg_Database::CACHE_TTL );
		}
		return $counts;
	}

	/**
	 * Return filtered image IDs for audit screens, jobs, and CLI.
	 *
	 * @param array $filters Audit filters.
	 * @param int   $limit   Maximum results.
	 * @param int   $offset  Result offset.
	 * @return array Attachment IDs.
	 */
	public function query_ids( $filters = array(), $limit = 100, $offset = 0 ) {
		global $wpdb;
		$filters = is_array( $filters ) ? $filters : array();
		$where   = $wpdb->prepare( "p.post_type = 'attachment' AND p.post_status = 'inherit' AND p.post_mime_type LIKE %s", 'image/%' );

		if ( ! empty( $filters['missing_field'] ) ) {
			$field = sanitize_key( $filters['missing_field'] );
			if ( 'alt_text' === $field ) {
				$where .= " AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} am WHERE am.post_id=p.ID AND am.meta_key='_wp_attachment_image_alt' AND TRIM(am.meta_value)!='')";
				if ( empty( $filters['include_decorative'] ) ) {
					$where .= " AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} dm WHERE dm.post_id=p.ID AND dm.meta_key='_occ_idg_decorative' AND dm.meta_value='1')";
				}
			} elseif ( 'title' === $field ) {
				$where .= $wpdb->prepare( ' AND TRIM(p.post_title) = %s', '' );
			} elseif ( 'caption' === $field ) {
				$where .= $wpdb->prepare( ' AND TRIM(p.post_excerpt) = %s', '' );
			} elseif ( 'description' === $field ) {
				$where .= $wpdb->prepare( ' AND TRIM(p.post_content) = %s', '' );
			}
		}
		if ( ! empty( $filters['uploader'] ) ) {
			$where .= $wpdb->prepare( ' AND p.post_author=%d', absint( $filters['uploader'] ) );
		}
		if ( ! empty( $filters['parent'] ) ) {
			$where .= $wpdb->prepare( ' AND p.post_parent=%d', absint( $filters['parent'] ) );
		}
		if ( ! empty( $filters['mime_type'] ) ) {
			$where .= $wpdb->prepare( ' AND p.post_mime_type=%s', sanitize_mime_type( $filters['mime_type'] ) );
		}
		if ( ! empty( $filters['date_from'] ) ) {
			$where .= $wpdb->prepare( ' AND p.post_date >= %s', sanitize_text_field( $filters['date_from'] ) . ' 00:00:00' );
		}
		if ( ! empty( $filters['date_to'] ) ) {
			$where .= $wpdb->prepare( ' AND p.post_date <= %s', sanitize_text_field( $filters['date_to'] ) . ' 23:59:59' );
		}
		if ( isset( $filters['processed'] ) && '' !== $filters['processed'] ) {
			if ( (bool) $filters['processed'] ) {
				$where .= " AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} pm WHERE pm.post_id=p.ID AND pm.meta_key='_occ_idg_last_processed' AND pm.meta_value!='')";
			} else {
				$where .= " AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} pm WHERE pm.post_id=p.ID AND pm.meta_key='_occ_idg_last_processed' AND pm.meta_value!='')";
			}
		}
		if ( ! empty( $filters['review_status'] ) ) {
			$where .= $wpdb->prepare( " AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} rm WHERE rm.post_id=p.ID AND rm.meta_key='_occ_idg_review_status' AND rm.meta_value=%s)", sanitize_key( $filters['review_status'] ) );
		}
		if ( ! empty( $filters['provider'] ) ) {
			$where .= $wpdb->prepare( " AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} pm2 WHERE pm2.post_id=p.ID AND pm2.meta_key='_occ_idg_last_provider' AND pm2.meta_value=%s)", sanitize_key( $filters['provider'] ) );
		}
		if ( ! empty( $filters['decorative_status'] ) ) {
			if ( 'decorative' === $filters['decorative_status'] ) {
				$where .= " AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} dm2 WHERE dm2.post_id=p.ID AND dm2.meta_key='_occ_idg_decorative' AND dm2.meta_value='1')";
			} else {
				$where .= " AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} dm2 WHERE dm2.post_id=p.ID AND dm2.meta_key='_occ_idg_decorative' AND dm2.meta_value='1')";
			}
		}
		if ( ! empty( $filters['batch_id'] ) ) {
			$where .= $wpdb->prepare( " AND EXISTS (SELECT 1 FROM {$wpdb->prefix}occ_idg_batch_items bi WHERE bi.attachment_id=p.ID AND bi.batch_id=%d)", absint( $filters['batch_id'] ) );
		}
		if ( ! empty( $filters['processing_status'] ) ) {
			$where .= $wpdb->prepare( " AND EXISTS (SELECT 1 FROM {$wpdb->prefix}occ_idg_batch_items bis WHERE bis.attachment_id=p.ID AND bis.status=%s)", sanitize_key( $filters['processing_status'] ) );
		}
		if ( ! empty( $filters['confidence'] ) ) {
			$where .= $wpdb->prepare( " AND EXISTS (SELECT 1 FROM {$wpdb->prefix}occ_idg_suggestions sg WHERE sg.attachment_id=p.ID AND sg.confidence=%s)", sanitize_key( $filters['confidence'] ) );
		}
		if ( ! empty( $filters['extension'] ) ) {
			$extension = ltrim( strtolower( preg_replace( '/[^a-z0-9]/i', '', $filters['extension'] ) ), '.' );
			if ( $extension ) {
				$where .= $wpdb->prepare( " AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} fm WHERE fm.post_id=p.ID AND fm.meta_key='_wp_attached_file' AND fm.meta_value LIKE %s)", '%.' . $wpdb->esc_like( $extension ) );
			}
		}

		$order_by = 'post_date DESC, ID DESC';
		if ( isset( $filters['order'] ) && 'random' === $filters['order'] ) {
			$order_by = 'RAND()';
		} elseif ( isset( $filters['order'] ) && 'oldest' === $filters['order'] ) {
			$order_by = 'post_date ASC, ID ASC';
		}
		$has_file_filters = ! empty( $filters['min_width'] ) || ! empty( $filters['max_width'] ) || ! empty( $filters['min_height'] ) || ! empty( $filters['max_height'] ) || ! empty( $filters['min_file_size'] ) || ! empty( $filters['max_file_size'] );
		$query_limit      = $has_file_filters ? 10000 : min( 10000, max( 1, absint( $limit ) ) );
		$query_offset     = $has_file_filters ? 0 : max( 0, absint( $offset ) );

		// Random selections must be fresh. Recheck dimensions and file sizes on every request.
		$cacheable = 'RAND()' !== $order_by;
		$key       = Occidg_Database::cache_key( __FUNCTION__, array( $filters, $query_limit, $query_offset, wp_cache_get_last_changed( 'posts' ) ) );
		$ids       = $cacheable ? wp_cache_get( $key, Occidg_Database::CACHE_GROUP ) : false;
		if ( false === $ids ) {
			$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Audit filters span attachment metadata and custom tables.
				"SELECT p.ID FROM {$wpdb->posts} p WHERE " . $where . ' ORDER BY ' . sanitize_sql_orderby( $order_by ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Each filter is prepared above and ordering uses fixed literals.
				. $wpdb->prepare( ' LIMIT %d OFFSET %d', $query_limit, $query_offset )
			);
			$ids = array_map( 'absint', (array) $ids );
			if ( $cacheable && ! $wpdb->last_error ) {
				wp_cache_set( $key, $ids, Occidg_Database::CACHE_GROUP, Occidg_Database::CACHE_TTL );
			}
		}

		if ( $has_file_filters ) {
			$ids = array_values(
				array_filter(
					$ids,
					function ( $attachment_id ) use ( $filters ) {
						$metadata = wp_get_attachment_metadata( $attachment_id );
						$width    = isset( $metadata['width'] ) ? (int) $metadata['width'] : 0;
						$height   = isset( $metadata['height'] ) ? (int) $metadata['height'] : 0;
						$file     = get_attached_file( $attachment_id );
						$size     = $file && file_exists( $file ) ? (int) filesize( $file ) : 0;
						return ( empty( $filters['min_width'] ) || $width >= (int) $filters['min_width'] )
							&& ( empty( $filters['max_width'] ) || $width <= (int) $filters['max_width'] )
							&& ( empty( $filters['min_height'] ) || $height >= (int) $filters['min_height'] )
							&& ( empty( $filters['max_height'] ) || $height <= (int) $filters['max_height'] )
							&& ( empty( $filters['min_file_size'] ) || $size >= (int) $filters['min_file_size'] )
							&& ( empty( $filters['max_file_size'] ) || $size <= (int) $filters['max_file_size'] );
					}
				)
			);
			$ids = array_slice( $ids, max( 0, absint( $offset ) ), min( 10000, max( 1, absint( $limit ) ) ) );
		}
		return $ids;
	}
}

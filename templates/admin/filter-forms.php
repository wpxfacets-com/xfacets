<?php
/**
 * Admin filter forms list template.
 *
 * @package XFacets/Templates/Admin
 * @var XFacets_Filter_Form[] $items
 */

defined( 'ABSPATH' ) || exit;

?>
<div class="wrap xkit xfacets">
	<div class="wp-header-end"></div>
	<div class="d-flex align-center flex-wrap">
		<h1 class="me-16"><?php esc_html_e( 'XFacets filter forms', 'xfacets' ); ?></h1>
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=xfacets-filter-forms&id=' ) ); ?>" class="btn btn-primary ms-auto">
			<?php esc_html_e( 'Add new filter form', 'xfacets' ); ?>
		</a>
	</div>

	<div id="xfacets-admin-filter-forms" class="mt-24 box-container">
		<div class="xfacets-title-wrapper">
			<h2 class="h3"><?php esc_html_e( 'Manage filter forms', 'xfacets' ); ?></h2>
			<span><?php esc_html_e( 'Here you can configure your filter forms so you can later use them in your pages.', 'xfacets' ); ?></span>
		</div>

		<table class="wp-list-table widefat fixed striped table-view-list">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Filter form', 'xfacets' ); ?></th>
					<th class="d-md-table-cell"><?php esc_html_e( 'Form shortcode', 'xfacets' ); ?></th>
					<th class="d-md-table-cell"><?php esc_html_e( 'Actions', 'xfacets' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $items as $xfacets_item ) { ?>
					<?php
					$xfacets_edit_url = add_query_arg(
						array(
							'page' => 'xfacets-filter-forms',
							'id'   => $xfacets_item->get_id(),
						),
						admin_url( 'admin.php' )
					);
					?>
					<tr>
						<td>
							<?php echo esc_html( $xfacets_item->get_name() ); ?>
							<hr class="d-md-none" />
							<ul class="d-md-none m-0">
								<li class="fs-12">
									<strong><?php esc_html_e( 'Form Shortcode:', 'xfacets' ); ?></strong>
									[xfacets_filter_form form-id="<?php echo esc_attr( $xfacets_item->get_id() ); ?>"]
								</li>
							</ul>
							<hr class="d-md-none" />
							<div class="d-md-none">
								<a class="text-primary" href="<?php echo esc_url( $xfacets_edit_url ); ?>"><?php esc_html_e( 'Edit', 'xfacets' ); ?></a>
							</div>
						</td>
						<td class="d-md-table-cell">[xfacets_filter_form form-id="<?php echo esc_attr( $xfacets_item->get_id() ); ?>"]</td>
						<td class="d-md-table-cell">
							<a class="text-primary" href="<?php echo esc_url( $xfacets_edit_url ); ?>"><?php esc_html_e( 'Edit', 'xfacets' ); ?></a>
						</td>
					</tr>
				<?php } ?>
			</tbody>
		</table>
	</div>
</div>

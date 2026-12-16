<div class="feature">
	<div class="feature-image primary-color">
		<?php the_post_thumbnail('portfolio'); ?>
	</div>
	<div class="feature-body">
		<?php cpotheme_icon(get_post_meta(get_the_ID(), 'feature_icon', true), 'feature-icon primary-color-bg'); ?>
		<h3 class="feature-title">
			<a href="<?php the_field('link', $post->ID); ?>"><?php the_title(); ?></a>
		</h3>
		<div class="feature-content">
			<?php the_content(); ?><?php cpotheme_edit(); ?>
		</div>
	</div>
</div>
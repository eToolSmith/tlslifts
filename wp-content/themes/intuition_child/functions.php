<?php
function theme_enqueue_styles() {
    wp_enqueue_style( 'parent-style', get_template_directory_uri().'/style.css' );
}
add_action( 'wp_enqueue_scripts', 'theme_enqueue_styles' );


add_action( 'product_listing_end', 'product_listing_term', 10 );

function product_listing_term(){

    $term = get_queried_object();
    //var_dump($term->term_id);
    if($term != null){
        $title_for_images_block = get_field( "title_for_images_block", $term);
        $product_category_images = get_field( "product_category_images", $term);
        if(!empty($product_category_images))
        {
            echo '<div class="block-product_category_images">';
            echo '<h3 class="block-title">'.$title_for_images_block.'</h3>';
            echo '<ul class="list-product_category_images">';
            foreach ($product_category_images as $item){
                //var_dump($item['image']);
                $img_style = "";
                $image_attributes = wp_get_attachment_image_src( $item['image'], "full" );
                if(($term->term_id == 33 || $term->term_id == 48) && (int)$item['image'] == 2066){
                    $img_style = 'style="max-width:180px;"';
                }elseif(($term->term_id == 33 || $term->term_id == 48) && (int)$item['image'] == 2067){
                    $img_style = 'style="max-width:150px;"';
                }elseif(($term->term_id == 33 || $term->term_id == 48) && (int)$item['image'] == 2068){
                    $img_style = 'style="max-width:180px;"';
                }elseif($term->term_id == 40 && (int)$item['image'] == 2085){
                    $img_style = 'style="max-width:160px;width:160px;"';
                }elseif($term->term_id == 40 &&  (int)$item['image'] == 2084){
                    $img_style = 'style="max-width:150px;width:150px;"';
                }
                ?>
                <li class="item">
                    <div class="image-wrapper">
                        <img <?php echo $img_style; ?> alt="<?php echo $item['title']; ?>" width="<?php echo $image_attributes[1];?>" height="<?php echo $image_attributes[2];?>" src="<?php echo $image_attributes[0];?>">
                    </div>
                    <p class="title"><?php echo $item['title']; ?></p>
                </li>
                <?php
            }
            echo '</ul></div>';
        }
    }
}

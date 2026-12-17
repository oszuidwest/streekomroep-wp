<?php

$context = Timber::context();
$context['post'] = Timber::get_post();

// Desking: the front page is its own blocks; is_page() is false when the front page shows the latest posts.
$context['blocks'] = is_page() ? do_blocks(get_post()->post_content) : '';

Timber::render('front-page.twig', $context);

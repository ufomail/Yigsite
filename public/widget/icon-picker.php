<?php
/**
 * 图标选择器独立页面
 * 通过 ?field=xxx 接收父表单字段名，选中图标后回填并关闭弹窗
 */
$field = $_GET['field'] ?? '';

// Font Awesome 4.7 图标列表
$fa_icons = [
    'fa fa-500px','fa fa-adjust','fa fa-adn','fa fa-align-center','fa fa-align-justify',
    'fa fa-align-left','fa fa-align-right','fa fa-amazon','fa fa-ambulance','fa fa-anchor',
    'fa fa-android','fa fa-angellist','fa fa-angle-double-down','fa fa-angle-double-left',
    'fa fa-angle-double-right','fa fa-angle-double-up','fa fa-angle-down','fa fa-angle-left',
    'fa fa-angle-right','fa fa-angle-up','fa fa-apple','fa fa-archive','fa fa-area-chart',
    'fa fa-arrow-circle-down','fa fa-arrow-circle-left','fa fa-arrow-circle-o-down',
    'fa fa-arrow-circle-o-left','fa fa-arrow-circle-o-right','fa fa-arrow-circle-o-up',
    'fa fa-arrow-circle-right','fa fa-arrow-circle-up','fa fa-arrow-down','fa fa-arrow-left',
    'fa fa-arrow-right','fa fa-arrows','fa fa-arrows-alt','fa fa-arrows-h','fa fa-arrows-v',
    'fa fa-arrow-up','fa fa-asterisk','fa fa-at','fa fa-automobile','fa fa-backward',
    'fa fa-balance-scale','fa fa-ban','fa fa-bank','fa fa-bar-chart','fa fa-bar-chart-o',
    'fa fa-barcode','fa fa-bars','fa fa-battery-0','fa fa-battery-1','fa fa-battery-2',
    'fa fa-battery-3','fa fa-battery-4','fa fa-battery-empty','fa fa-battery-full',
    'fa fa-battery-half','fa fa-battery-quarter','fa fa-battery-three-quarters','fa fa-bed',
    'fa fa-beer','fa fa-behance','fa fa-behance-square','fa fa-bell','fa fa-bell-o',
    'fa fa-bell-slash','fa fa-bell-slash-o','fa fa-bicycle','fa fa-binoculars',
    'fa fa-birthday-cake','fa fa-bitbucket','fa fa-bitbucket-square','fa fa-bitcoin',
    'fa fa-black-tie','fa fa-bluetooth','fa fa-bluetooth-b','fa fa-bold','fa fa-bolt',
    'fa fa-bomb','fa fa-book','fa fa-bookmark','fa fa-bookmark-o','fa fa-briefcase',
    'fa fa-btc','fa fa-bug','fa fa-building','fa fa-building-o','fa fa-bullhorn',
    'fa fa-bullseye','fa fa-bus','fa fa-buysellads','fa fa-cab','fa fa-calculator',
    'fa fa-calendar','fa fa-calendar-check-o','fa fa-calendar-minus-o','fa fa-calendar-o',
    'fa fa-calendar-plus-o','fa fa-calendar-times-o','fa fa-camera','fa fa-camera-retro',
    'fa fa-car','fa fa-caret-down','fa fa-caret-left','fa fa-caret-right',
    'fa fa-caret-square-o-down','fa fa-caret-square-o-left','fa fa-caret-square-o-right',
    'fa fa-caret-square-o-up','fa fa-caret-up','fa fa-cart-arrow-down','fa fa-cart-plus',
    'fa fa-cc','fa fa-cc-amex','fa fa-cc-diners-club','fa fa-cc-discover','fa fa-cc-jcb',
    'fa fa-cc-mastercard','fa fa-cc-paypal','fa fa-cc-stripe','fa fa-cc-visa',
    'fa fa-certificate','fa fa-chain','fa fa-chain-broken','fa fa-check','fa fa-check-circle',
    'fa fa-check-circle-o','fa fa-check-square','fa fa-check-square-o',
    'fa fa-chevron-circle-down','fa fa-chevron-circle-left','fa fa-chevron-circle-right',
    'fa fa-chevron-circle-up','fa fa-chevron-down','fa fa-chevron-left','fa fa-chevron-right',
    'fa fa-chevron-up','fa fa-child','fa fa-chrome','fa fa-circle','fa fa-circle-o',
    'fa fa-circle-o-notch','fa fa-circle-thin','fa fa-clipboard','fa fa-clock-o','fa fa-clone',
    'fa fa-close','fa fa-cloud','fa fa-cloud-download','fa fa-cloud-upload','fa fa-cny',
    'fa fa-code','fa fa-code-fork','fa fa-codepen','fa fa-codiepie','fa fa-coffee','fa fa-cog',
    'fa fa-cogs','fa fa-columns','fa fa-comment','fa fa-commenting','fa fa-commenting-o',
    'fa fa-comment-o','fa fa-comments','fa fa-comments-o','fa fa-compass','fa fa-compress',
    'fa fa-connectdevelop','fa fa-contao','fa fa-copy','fa fa-copyright',
    'fa fa-creative-commons','fa fa-credit-card','fa fa-credit-card-alt','fa fa-crop',
    'fa fa-crosshairs','fa fa-css3','fa fa-cube','fa fa-cubes','fa fa-cut','fa fa-cutlery',
    'fa fa-dashboard','fa fa-dashcube','fa fa-database','fa fa-dedent','fa fa-delicious',
    'fa fa-desktop','fa fa-deviantart','fa fa-diamond','fa fa-digg','fa fa-dollar',
    'fa fa-dot-circle-o','fa fa-download','fa fa-dribbble','fa fa-dropbox','fa fa-drupal',
    'fa fa-edge','fa fa-edit','fa fa-eject','fa fa-ellipsis-h','fa fa-ellipsis-v',
    'fa fa-empire','fa fa-envelope','fa fa-envelope-o','fa fa-envelope-square','fa fa-eraser',
    'fa fa-eur','fa fa-euro','fa fa-exchange','fa fa-exclamation','fa fa-exclamation-circle',
    'fa fa-exclamation-triangle','fa fa-expand','fa fa-expeditedssl','fa fa-external-link',
    'fa fa-external-link-square','fa fa-eye','fa fa-eyedropper','fa fa-eye-slash',
    'fa fa-facebook','fa fa-facebook-f','fa fa-facebook-official','fa fa-facebook-square',
    'fa fa-fast-backward','fa fa-fast-forward','fa fa-fax','fa fa-feed','fa fa-female',
    'fa fa-fighter-jet','fa fa-file','fa fa-file-archive-o','fa fa-file-audio-o',
    'fa fa-file-code-o','fa fa-file-excel-o','fa fa-file-image-o','fa fa-file-movie-o',
    'fa fa-file-o','fa fa-file-pdf-o','fa fa-file-photo-o','fa fa-file-picture-o',
    'fa fa-file-powerpoint-o','fa fa-files-o','fa fa-file-sound-o','fa fa-file-text',
    'fa fa-file-text-o','fa fa-file-video-o','fa fa-file-word-o','fa fa-file-zip-o',
    'fa fa-film','fa fa-filter','fa fa-fire','fa fa-fire-extinguisher','fa fa-firefox',
    'fa fa-flag','fa fa-flag-checkered','fa fa-flag-o','fa fa-flash','fa fa-flask',
    'fa fa-flickr','fa fa-floppy-o','fa fa-folder','fa fa-folder-o','fa fa-folder-open',
    'fa fa-folder-open-o','fa fa-font','fa fa-fonticons','fa fa-fort-awesome','fa fa-forumbee',
    'fa fa-forward','fa fa-foursquare','fa fa-frown-o','fa fa-futbol-o','fa fa-gamepad',
    'fa fa-gavel','fa fa-gbp','fa fa-ge','fa fa-gear','fa fa-gears','fa fa-genderless',
    'fa fa-get-pocket','fa fa-gg','fa fa-gg-circle','fa fa-gift','fa fa-git','fa fa-github',
    'fa fa-github-alt','fa fa-github-square','fa fa-git-square','fa fa-gittip','fa fa-glass',
    'fa fa-globe','fa fa-google','fa fa-google-plus','fa fa-google-plus-square',
    'fa fa-google-wallet','fa fa-graduation-cap','fa fa-gratipay','fa fa-group',
    'fa fa-hacker-news','fa fa-hand-grab-o','fa fa-hand-lizard-o','fa fa-hand-o-down',
    'fa fa-hand-o-left','fa fa-hand-o-right','fa fa-hand-o-up','fa fa-hand-paper-o',
    'fa fa-hand-peace-o','fa fa-hand-pointer-o','fa fa-hand-rock-o','fa fa-hand-scissors-o',
    'fa fa-hand-spock-o','fa fa-hand-stop-o','fa fa-hashtag','fa fa-hdd-o','fa fa-header',
    'fa fa-headphones','fa fa-heart','fa fa-heartbeat','fa fa-heart-o','fa fa-history',
    'fa fa-home','fa fa-hospital-o','fa fa-hotel','fa fa-hourglass','fa fa-hourglass-1',
    'fa fa-hourglass-2','fa fa-hourglass-3','fa fa-hourglass-end','fa fa-hourglass-half',
    'fa fa-hourglass-o','fa fa-hourglass-start','fa fa-houzz','fa fa-h-square','fa fa-html5',
    'fa fa-i-cursor','fa fa-ils','fa fa-image','fa fa-inbox','fa fa-indent','fa fa-industry',
    'fa fa-info','fa fa-info-circle','fa fa-inr','fa fa-instagram','fa fa-institution',
    'fa fa-internet-explorer','fa fa-intersex','fa fa-ioxhost','fa fa-italic','fa fa-joomla',
    'fa fa-jpy','fa fa-jsfiddle','fa fa-key','fa fa-keyboard-o','fa fa-krw','fa fa-language',
    'fa fa-laptop','fa fa-lastfm','fa fa-lastfm-square','fa fa-leaf','fa fa-leanpub',
    'fa fa-legal','fa fa-lemon-o','fa fa-level-down','fa fa-level-up','fa fa-life-bouy',
    'fa fa-life-buoy','fa fa-life-ring','fa fa-life-saver','fa fa-lightbulb-o',
    'fa fa-line-chart','fa fa-link','fa fa-linkedin','fa fa-linkedin-square','fa fa-linux',
    'fa fa-list','fa fa-list-alt','fa fa-list-ol','fa fa-list-ul','fa fa-location-arrow',
    'fa fa-lock','fa fa-long-arrow-down','fa fa-long-arrow-left','fa fa-long-arrow-right',
    'fa fa-long-arrow-up','fa fa-magic','fa fa-magnet','fa fa-mail-forward','fa fa-mail-reply',
    'fa fa-mail-reply-all','fa fa-male','fa fa-map','fa fa-map-marker','fa fa-map-o',
    'fa fa-map-pin','fa fa-map-signs','fa fa-mars','fa fa-mars-double','fa fa-mars-stroke',
    'fa fa-mars-stroke-h','fa fa-mars-stroke-v','fa fa-maxcdn','fa fa-meanpath','fa fa-medium',
    'fa fa-medkit','fa fa-meh-o','fa fa-mercury','fa fa-microphone','fa fa-microphone-slash',
    'fa fa-minus','fa fa-minus-circle','fa fa-minus-square','fa fa-minus-square-o',
    'fa fa-mixcloud','fa fa-mobile','fa fa-mobile-phone','fa fa-modx','fa fa-money',
    'fa fa-moon-o','fa fa-mortar-board','fa fa-motorcycle','fa fa-mouse-pointer','fa fa-music',
    'fa fa-navicon','fa fa-neuter','fa fa-newspaper-o','fa fa-object-group',
    'fa fa-object-ungroup','fa fa-odnoklassniki','fa fa-odnoklassniki-square','fa fa-opencart',
    'fa fa-openid','fa fa-opera','fa fa-optin-monster','fa fa-outdent','fa fa-pagelines',
    'fa fa-paint-brush','fa fa-paperclip','fa fa-paper-plane','fa fa-paper-plane-o',
    'fa fa-paragraph','fa fa-paste','fa fa-pause','fa fa-pause-circle','fa fa-pause-circle-o',
    'fa fa-paw','fa fa-paypal','fa fa-pencil','fa fa-pencil-square','fa fa-pencil-square-o',
    'fa fa-percent','fa fa-phone','fa fa-phone-square','fa fa-photo','fa fa-picture-o',
    'fa fa-pie-chart','fa fa-pied-piper','fa fa-pied-piper-alt','fa fa-pinterest',
    'fa fa-pinterest-p','fa fa-pinterest-square','fa fa-plane','fa fa-play','fa fa-play-circle',
    'fa fa-play-circle-o','fa fa-plug','fa fa-plus','fa fa-plus-circle','fa fa-plus-square',
    'fa fa-plus-square-o','fa fa-power-off','fa fa-print','fa fa-product-hunt',
    'fa fa-puzzle-piece','fa fa-qq','fa fa-qrcode','fa fa-question','fa fa-question-circle',
    'fa fa-quote-left','fa fa-quote-right','fa fa-ra','fa fa-random','fa fa-rebel',
    'fa fa-recycle','fa fa-reddit','fa fa-reddit-alien','fa fa-reddit-square','fa fa-refresh',
    'fa fa-registered','fa fa-remove','fa fa-renren','fa fa-reorder','fa fa-repeat',
    'fa fa-reply','fa fa-reply-all','fa fa-retweet','fa fa-rmb','fa fa-road','fa fa-rocket',
    'fa fa-rotate-left','fa fa-rotate-right','fa fa-rouble','fa fa-rss','fa fa-rss-square',
    'fa fa-rub','fa fa-ruble','fa fa-rupee','fa fa-safari','fa fa-save','fa fa-scissors',
    'fa fa-scribd','fa fa-search','fa fa-search-minus','fa fa-search-plus','fa fa-sellsy',
    'fa fa-send','fa fa-send-o','fa fa-server','fa fa-share','fa fa-share-alt',
    'fa fa-share-alt-square','fa fa-share-square','fa fa-share-square-o','fa fa-shekel',
    'fa fa-sheqel','fa fa-shield','fa fa-ship','fa fa-shirtsinbulk','fa fa-shopping-bag',
    'fa fa-shopping-basket','fa fa-shopping-cart','fa fa-signal','fa fa-sign-in',
    'fa fa-sign-out','fa fa-simplybuilt','fa fa-sitemap','fa fa-skyatlas','fa fa-skype',
    'fa fa-slack','fa fa-sliders','fa fa-slideshare','fa fa-smile-o','fa fa-soccer-ball-o',
    'fa fa-sort','fa fa-sort-alpha-asc','fa fa-sort-alpha-desc','fa fa-sort-amount-asc',
    'fa fa-sort-amount-desc','fa fa-sort-asc','fa fa-sort-desc','fa fa-sort-down',
    'fa fa-sort-numeric-asc','fa fa-sort-numeric-desc','fa fa-sort-up','fa fa-soundcloud',
    'fa fa-space-shuttle','fa fa-spoon','fa fa-spotify','fa fa-square','fa fa-square-o',
    'fa fa-stack-exchange','fa fa-stack-overflow','fa fa-star','fa fa-star-half',
    'fa fa-star-half-empty','fa fa-star-half-full','fa fa-star-half-o','fa fa-star-o',
    'fa fa-steam','fa fa-steam-square','fa fa-step-backward','fa fa-step-forward',
    'fa fa-stethoscope','fa fa-sticky-note','fa fa-sticky-note-o','fa fa-stop',
    'fa fa-stop-circle','fa fa-stop-circle-o','fa fa-street-view','fa fa-strikethrough',
    'fa fa-stumbleupon','fa fa-stumbleupon-circle','fa fa-subscript','fa fa-subway',
    'fa fa-suitcase','fa fa-sun-o','fa fa-superscript','fa fa-support','fa fa-table',
    'fa fa-tablet','fa fa-tachometer','fa fa-tag','fa fa-tags','fa fa-tasks','fa fa-taxi',
    'fa fa-television','fa fa-tencent-weibo','fa fa-terminal','fa fa-text-height',
    'fa fa-text-width','fa fa-th','fa fa-th-large','fa fa-th-list','fa fa-thumbs-down',
    'fa fa-thumbs-o-down','fa fa-thumbs-o-up','fa fa-thumbs-up','fa fa-thumb-tack',
    'fa fa-ticket','fa fa-times','fa fa-times-circle','fa fa-times-circle-o','fa fa-tint',
    'fa fa-toggle-down','fa fa-toggle-left','fa fa-toggle-off','fa fa-toggle-on',
    'fa fa-toggle-right','fa fa-toggle-up','fa fa-trademark','fa fa-train','fa fa-transgender',
    'fa fa-transgender-alt','fa fa-trash','fa fa-trash-o','fa fa-tree','fa fa-trello',
    'fa fa-tripadvisor','fa fa-trophy','fa fa-truck','fa fa-try','fa fa-tty','fa fa-tumblr',
    'fa fa-tumblr-square','fa fa-turkish-lira','fa fa-tv','fa fa-twitch','fa fa-twitter',
    'fa fa-twitter-square','fa fa-umbrella','fa fa-underline','fa fa-undo','fa fa-university',
    'fa fa-unlink','fa fa-unlock','fa fa-unlock-alt','fa fa-unsorted','fa fa-upload',
    'fa fa-usb','fa fa-usd','fa fa-user','fa fa-user-md','fa fa-user-plus','fa fa-users',
    'fa fa-user-secret','fa fa-user-times','fa fa-venus','fa fa-venus-double',
    'fa fa-venus-mars','fa fa-viacoin','fa fa-video-camera','fa fa-vimeo','fa fa-vimeo-square',
    'fa fa-vine','fa fa-vk','fa fa-volume-down','fa fa-volume-off','fa fa-volume-up',
    'fa fa-warning','fa fa-wechat','fa fa-weibo','fa fa-weixin','fa fa-whatsapp',
    'fa fa-wheelchair','fa fa-wifi','fa fa-wikipedia-w','fa fa-windows','fa fa-won',
    'fa fa-wordpress','fa fa-wrench','fa fa-xing','fa fa-xing-square','fa fa-yahoo',
    'fa fa-yc','fa fa-y-combinator','fa fa-y-combinator-square','fa fa-yc-square',
    'fa fa-yelp','fa fa-yen','fa fa-youtube','fa fa-youtube-play','fa fa-youtube-square',
];

// Bootstrap Glyphicons 图标列表
$glyphicons = [
    'glyphicon glyphicon-adjust','glyphicon glyphicon-alert','glyphicon glyphicon-align-center',
    'glyphicon glyphicon-align-justify','glyphicon glyphicon-align-left',
    'glyphicon glyphicon-align-right','glyphicon glyphicon-apple',
    'glyphicon glyphicon-arrow-down','glyphicon glyphicon-arrow-left',
    'glyphicon glyphicon-arrow-right','glyphicon glyphicon-arrow-up',
    'glyphicon glyphicon-asterisk','glyphicon glyphicon-baby-formula',
    'glyphicon glyphicon-backward','glyphicon glyphicon-ban-circle',
    'glyphicon glyphicon-barcode','glyphicon glyphicon-bed','glyphicon glyphicon-bell',
    'glyphicon glyphicon-bishop','glyphicon glyphicon-bitcoin','glyphicon glyphicon-blackboard',
    'glyphicon glyphicon-bold','glyphicon glyphicon-book','glyphicon glyphicon-bookmark',
    'glyphicon glyphicon-briefcase','glyphicon glyphicon-btc','glyphicon glyphicon-bullhorn',
    'glyphicon glyphicon-calendar','glyphicon glyphicon-camera','glyphicon glyphicon-cd',
    'glyphicon glyphicon-certificate','glyphicon glyphicon-check',
    'glyphicon glyphicon-chevron-down','glyphicon glyphicon-chevron-left',
    'glyphicon glyphicon-chevron-right','glyphicon glyphicon-chevron-up',
    'glyphicon glyphicon-circle-arrow-down','glyphicon glyphicon-circle-arrow-left',
    'glyphicon glyphicon-circle-arrow-right','glyphicon glyphicon-circle-arrow-up',
    'glyphicon glyphicon-cloud','glyphicon glyphicon-cloud-download',
    'glyphicon glyphicon-cloud-upload','glyphicon glyphicon-cog',
    'glyphicon glyphicon-collapse-down','glyphicon glyphicon-collapse-up',
    'glyphicon glyphicon-comment','glyphicon glyphicon-compressed',
    'glyphicon glyphicon-console','glyphicon glyphicon-copy',
    'glyphicon glyphicon-copyright-mark','glyphicon glyphicon-credit-card',
    'glyphicon glyphicon-cutlery','glyphicon glyphicon-dashboard',
    'glyphicon glyphicon-download','glyphicon glyphicon-download-alt',
    'glyphicon glyphicon-duplicate','glyphicon glyphicon-earphone','glyphicon glyphicon-edit',
    'glyphicon glyphicon-education','glyphicon glyphicon-eject','glyphicon glyphicon-envelope',
    'glyphicon glyphicon-equalizer','glyphicon glyphicon-erase','glyphicon glyphicon-eur',
    'glyphicon glyphicon-euro','glyphicon glyphicon-exclamation-sign','glyphicon glyphicon-expand',
    'glyphicon glyphicon-export','glyphicon glyphicon-eye-close','glyphicon glyphicon-eye-open',
    'glyphicon glyphicon-facetime-video','glyphicon glyphicon-fast-backward',
    'glyphicon glyphicon-fast-forward','glyphicon glyphicon-file','glyphicon glyphicon-film',
    'glyphicon glyphicon-filter','glyphicon glyphicon-fire','glyphicon glyphicon-flag',
    'glyphicon glyphicon-flash','glyphicon glyphicon-floppy-disk',
    'glyphicon glyphicon-floppy-open','glyphicon glyphicon-floppy-remove',
    'glyphicon glyphicon-floppy-save','glyphicon glyphicon-floppy-saved',
    'glyphicon glyphicon-folder-close','glyphicon glyphicon-folder-open',
    'glyphicon glyphicon-font','glyphicon glyphicon-forward','glyphicon glyphicon-fullscreen',
    'glyphicon glyphicon-gbp','glyphicon glyphicon-gift','glyphicon glyphicon-glass',
    'glyphicon glyphicon-globe','glyphicon glyphicon-grain','glyphicon glyphicon-hand-down',
    'glyphicon glyphicon-hand-left','glyphicon glyphicon-hand-right',
    'glyphicon glyphicon-hand-up','glyphicon glyphicon-hdd','glyphicon glyphicon-hd-video',
    'glyphicon glyphicon-header','glyphicon glyphicon-headphones','glyphicon glyphicon-heart',
    'glyphicon glyphicon-heart-empty','glyphicon glyphicon-home','glyphicon glyphicon-hourglass',
    'glyphicon glyphicon-ice-lolly','glyphicon glyphicon-ice-lolly-tasted',
    'glyphicon glyphicon-import','glyphicon glyphicon-inbox','glyphicon glyphicon-indent-left',
    'glyphicon glyphicon-indent-right','glyphicon glyphicon-info-sign','glyphicon glyphicon-italic',
    'glyphicon glyphicon-jpy','glyphicon glyphicon-king','glyphicon glyphicon-knight',
    'glyphicon glyphicon-lamp','glyphicon glyphicon-leaf','glyphicon glyphicon-level-up',
    'glyphicon glyphicon-link','glyphicon glyphicon-list','glyphicon glyphicon-list-alt',
    'glyphicon glyphicon-lock','glyphicon glyphicon-log-in','glyphicon glyphicon-log-out',
    'glyphicon glyphicon-magnet','glyphicon glyphicon-map-marker','glyphicon glyphicon-menu-down',
    'glyphicon glyphicon-menu-hamburger','glyphicon glyphicon-menu-left',
    'glyphicon glyphicon-menu-right','glyphicon glyphicon-menu-up','glyphicon glyphicon-minus',
    'glyphicon glyphicon-minus-sign','glyphicon glyphicon-modal-window','glyphicon glyphicon-move',
    'glyphicon glyphicon-music','glyphicon glyphicon-new-window',
    'glyphicon glyphicon-object-align-bottom','glyphicon glyphicon-object-align-horizontal',
    'glyphicon glyphicon-object-align-left','glyphicon glyphicon-object-align-right',
    'glyphicon glyphicon-object-align-top','glyphicon glyphicon-object-align-vertical',
    'glyphicon glyphicon-off','glyphicon glyphicon-oil','glyphicon glyphicon-ok',
    'glyphicon glyphicon-ok-circle','glyphicon glyphicon-ok-sign','glyphicon glyphicon-open',
    'glyphicon glyphicon-open-file','glyphicon glyphicon-option-horizontal',
    'glyphicon glyphicon-option-vertical','glyphicon glyphicon-paperclip',
    'glyphicon glyphicon-paste','glyphicon glyphicon-pause','glyphicon glyphicon-pawn',
    'glyphicon glyphicon-pencil','glyphicon glyphicon-phone','glyphicon glyphicon-phone-alt',
    'glyphicon glyphicon-picture','glyphicon glyphicon-piggy-bank','glyphicon glyphicon-plane',
    'glyphicon glyphicon-play','glyphicon glyphicon-play-circle','glyphicon glyphicon-plus',
    'glyphicon glyphicon-plus-sign','glyphicon glyphicon-print','glyphicon glyphicon-pushpin',
    'glyphicon glyphicon-qrcode','glyphicon glyphicon-queen','glyphicon glyphicon-question-sign',
    'glyphicon glyphicon-random','glyphicon glyphicon-record','glyphicon glyphicon-refresh',
    'glyphicon glyphicon-registration-mark','glyphicon glyphicon-remove',
    'glyphicon glyphicon-remove-circle','glyphicon glyphicon-remove-sign',
    'glyphicon glyphicon-repeat','glyphicon glyphicon-resize-full',
    'glyphicon glyphicon-resize-horizontal','glyphicon glyphicon-resize-small',
    'glyphicon glyphicon-resize-vertical','glyphicon glyphicon-retweet','glyphicon glyphicon-road',
    'glyphicon glyphicon-rub','glyphicon glyphicon-ruble','glyphicon glyphicon-save',
    'glyphicon glyphicon-saved','glyphicon glyphicon-save-file','glyphicon glyphicon-scale',
    'glyphicon glyphicon-scissors','glyphicon glyphicon-screenshot','glyphicon glyphicon-sd-video',
    'glyphicon glyphicon-search','glyphicon glyphicon-send','glyphicon glyphicon-share',
    'glyphicon glyphicon-share-alt','glyphicon glyphicon-shopping-cart',
    'glyphicon glyphicon-signal','glyphicon glyphicon-sort',
    'glyphicon glyphicon-sort-by-alphabet','glyphicon glyphicon-sort-by-alphabet-alt',
    'glyphicon glyphicon-sort-by-attributes','glyphicon glyphicon-sort-by-attributes-alt',
    'glyphicon glyphicon-sort-by-order','glyphicon glyphicon-sort-by-order-alt',
    'glyphicon glyphicon-sound-5-1','glyphicon glyphicon-sound-6-1',
    'glyphicon glyphicon-sound-7-1','glyphicon glyphicon-sound-dolby',
    'glyphicon glyphicon-sound-stereo','glyphicon glyphicon-star',
    'glyphicon glyphicon-star-empty','glyphicon glyphicon-stats',
    'glyphicon glyphicon-step-backward','glyphicon glyphicon-step-forward',
    'glyphicon glyphicon-stop','glyphicon glyphicon-subscript','glyphicon glyphicon-subtitles',
    'glyphicon glyphicon-sunglasses','glyphicon glyphicon-superscript','glyphicon glyphicon-tag',
    'glyphicon glyphicon-tags','glyphicon glyphicon-tasks','glyphicon glyphicon-tent',
    'glyphicon glyphicon-text-background','glyphicon glyphicon-text-color',
    'glyphicon glyphicon-text-height','glyphicon glyphicon-text-size',
    'glyphicon glyphicon-text-width','glyphicon glyphicon-th','glyphicon glyphicon-th-large',
    'glyphicon glyphicon-th-list','glyphicon glyphicon-thumbs-down',
    'glyphicon glyphicon-thumbs-up','glyphicon glyphicon-time','glyphicon glyphicon-tint',
    'glyphicon glyphicon-tower','glyphicon glyphicon-transfer','glyphicon glyphicon-trash',
    'glyphicon glyphicon-tree-conifer','glyphicon glyphicon-tree-deciduous',
    'glyphicon glyphicon-triangle-bottom','glyphicon glyphicon-triangle-left',
    'glyphicon glyphicon-triangle-right','glyphicon glyphicon-triangle-top',
    'glyphicon glyphicon-unchecked','glyphicon glyphicon-upload','glyphicon glyphicon-usd',
    'glyphicon glyphicon-user','glyphicon glyphicon-volume-down',
    'glyphicon glyphicon-volume-off','glyphicon glyphicon-volume-up',
    'glyphicon glyphicon-warning-sign','glyphicon glyphicon-wrench','glyphicon glyphicon-xbt',
    'glyphicon glyphicon-yen','glyphicon glyphicon-zoom-in','glyphicon glyphicon-zoom-out',
];
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <title>选择图标</title>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=0">
    <link href="../admin/css/bootstrap.min.css?v=3.3.6" rel="stylesheet">
    <link href="../admin/css/font-awesome.css?v=4.7.0b" rel="stylesheet">
    <script src="../admin/js/jquery.min.js?v=2.1.4"></script>
    <style>
        .bs-glyphicons-list{padding-left:0;list-style:none}
        .bs-glyphicons li{float:left;width:20%;padding:10px;font-size:10px;line-height:1.4;text-align:center;background-color:#f9f9f9;border:1px solid #fff;cursor:pointer}
        .bs-glyphicons .glyphicon,.bs-glyphicons .fa{margin-top:5px;margin-bottom:10px;font-size:24px}
        .bs-glyphicons .glyphicon-class{display:block;text-align:center;white-space:nowrap;overflow:hidden}
        .bs-glyphicons li:hover{color:#fff;background-color:#563d7c}
        /* 2026-09-09 增强：搜索/切换工具栏样式 */
        .ip-tab{margin-right:4px;padding:4px 12px;border:1px solid #dcdcdc;background:#fff;border-radius:3px;cursor:pointer;font-size:12px;color:#333;outline:none}
        .ip-tab:hover{border-color:#563d7c;color:#563d7c}
        .ip-tab-on{background:#563d7c;color:#fff;border-color:#563d7c}
        .ip-tab-on:hover{color:#fff}
        #iconSearch{width:240px;padding:4px 8px;border:1px solid #dcdcdc;border-radius:3px;font-size:12px}
        #iconList li{display:block}
    </style>
</head>
<body>
<div class="ibox-content icons-box">
    <!-- 2026-09-09 增强：图标选择器搜索 + FontAwesome/Glyphicons 切换（原 693+263 全量平铺难找） -->
    <div style="padding:6px 4px 10px;overflow:hidden">
        <input type="text" id="iconSearch" placeholder="搜索图标名，如 user / trash / check">
        <span style="margin-left:10px;">
            <button type="button" class="ip-tab ip-tab-on" data-set="fa">FontAwesome</button>
            <button type="button" class="ip-tab" data-set="glyph">Glyphicons</button>
        </span>
        <span id="iconCount" style="float:right;color:#888;font-size:12px;line-height:26px;"></span>
    </div>
    <div class="bs-glyphicons">
        <ul class="bs-glyphicons-list" id="iconList">
            <?php foreach ($fa_icons as $icon): ?>
            <li data-set="fa" data-name="<?php echo htmlspecialchars($icon, ENT_QUOTES); ?>"><span class="<?php echo $icon; ?>" aria-hidden="true"></span><span class="glyphicon-class"><?php echo $icon; ?></span></li>
            <?php endforeach; ?>
            <?php foreach ($glyphicons as $icon): ?>
            <li data-set="glyph" data-name="<?php echo htmlspecialchars($icon, ENT_QUOTES); ?>"><span class="<?php echo $icon; ?>" aria-hidden="true"></span><span class="glyphicon-class"><?php echo $icon; ?></span></li>
            <?php endforeach; ?>
        </ul>
    </div>
    <script>
    $(function () {
        var curSet = 'fa', kw = '';
        // 选中回填父页面输入框（原协议：name=field）并关闭弹窗
        function pick($li) {
            var className = $li.find('span.glyphicon,span.fa').get(0).className;
            if (!className) return;
            parent.$('[name="<?php echo htmlspecialchars($field, ENT_QUOTES); ?>"]').val(className).trigger('change');
            parent.layer.close(parent.layer.getFrameIndex(window.name));
        }
        // 按当前 Tab + 搜索关键字渲染可见图标并刷新计数
        function render() {
            var shown = 0;
            $('#iconList li').each(function () {
                var $li = $(this);
                var ok = $li.data('set') === curSet
                    && (!kw || String($li.data('name')).toLowerCase().indexOf(kw) >= 0);
                $li.toggle(ok);
                if (ok) shown++;
            });
            $('#iconCount').text('当前 ' + shown + ' 个图标');
        }
        // 字体库切换（FontAwesome / Glyphicons）
        $('.ip-tab').on('click', function () {
            curSet = $(this).data('set');
            $('.ip-tab').removeClass('ip-tab-on');
            $(this).addClass('ip-tab-on');
            render();
        });
        // 实时搜索过滤（input 事件 + keyup 兜底）
        $('#iconSearch').on('input keyup', function () {
            kw = $.trim($(this).val()).toLowerCase();
            render();
        });
        // 点击回填（事件委托：过滤后/翻动元素均可用）
        $('#iconList').on('click', 'li', function () { pick($(this)); });
        render();
    });
    </script>
</div>
</body>
</html>
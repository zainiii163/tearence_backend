<?php

/**
 * Product and service categories for online stores.
 *
 * Each category has a slug (saved on the store), a name, keywords used to suggest it from a
 * store or product description, and sub-categories with their own keywords.
 * Existing slugs (fashion, electronics, home, food, beauty, sports, services, other) are kept.
 * Keywords are lower case; a keyword that is a word or phrase matches whole words only.
 */
return [
    'fashion' => ['name' => 'Fashion & Accessories', 'type' => 'product',
        'keywords' => ['clothes', 'clothing', 'fashion', 'dress', 'shirt', 'jeans', 'shoes', 'trainers', 'sneakers', 'bag', 'handbag', 'jewellery', 'jewelry', 'watch', 'hat', 'scarf', 'apparel', 'boutique', 'tailor'],
        'subcategories' => [
            'womens-clothing' => ['name' => "Women's clothing", 'keywords' => ['dress', 'skirt', 'blouse', 'womens', 'ladies']],
            'mens-clothing' => ['name' => "Men's clothing", 'keywords' => ['mens', 'suit', 'shirt', 'trousers']],
            'shoes' => ['name' => 'Shoes & trainers', 'keywords' => ['shoes', 'trainers', 'sneakers', 'boots', 'sandals']],
            'bags-jewellery' => ['name' => 'Bags & jewellery', 'keywords' => ['bag', 'handbag', 'jewellery', 'jewelry', 'necklace', 'ring', 'watch']],
        ]],
    'electronics' => ['name' => 'Electronics & Gadgets', 'type' => 'product',
        'keywords' => ['phone', 'smartphone', 'laptop', 'computer', 'tablet', 'camera', 'headphones', 'speaker', 'tv', 'television', 'charger', 'gadget', 'electronics', 'console', 'gaming'],
        'subcategories' => [
            'phones-tablets' => ['name' => 'Phones & tablets', 'keywords' => ['phone', 'smartphone', 'iphone', 'tablet', 'ipad']],
            'computers' => ['name' => 'Computers & laptops', 'keywords' => ['laptop', 'computer', 'monitor', 'keyboard', 'pc']],
            'audio-video' => ['name' => 'Audio, TV & cameras', 'keywords' => ['headphones', 'speaker', 'tv', 'television', 'camera']],
            'gaming' => ['name' => 'Gaming', 'keywords' => ['console', 'gaming', 'playstation', 'xbox', 'nintendo']],
        ]],
    'home' => ['name' => 'Home & Living', 'type' => 'product',
        'keywords' => ['furniture', 'sofa', 'table', 'chair', 'bed', 'mattress', 'curtains', 'rug', 'lamp', 'kitchenware', 'decor', 'bedding', 'appliance', 'home'],
        'subcategories' => [
            'furniture' => ['name' => 'Furniture', 'keywords' => ['furniture', 'sofa', 'table', 'chair', 'bed', 'wardrobe']],
            'decor' => ['name' => 'Decor & lighting', 'keywords' => ['decor', 'lamp', 'rug', 'curtains', 'candle']],
            'kitchen' => ['name' => 'Kitchen & dining', 'keywords' => ['kitchenware', 'cookware', 'plates', 'cutlery', 'appliance']],
        ]],
    'garden' => ['name' => 'Garden & Outdoor', 'type' => 'product',
        'keywords' => ['garden', 'plants', 'seeds', 'lawn', 'patio', 'bbq', 'barbecue', 'tools', 'outdoor', 'greenhouse'],
        'subcategories' => [
            'plants-seeds' => ['name' => 'Plants & seeds', 'keywords' => ['plants', 'seeds', 'flowers', 'bulbs']],
            'garden-tools' => ['name' => 'Garden tools & furniture', 'keywords' => ['tools', 'patio', 'lawn', 'shed']],
        ]],
    'food' => ['name' => 'Food & Grocery', 'type' => 'product',
        'keywords' => ['food', 'grocery', 'snacks', 'cake', 'bakery', 'coffee', 'tea', 'spices', 'sauce', 'honey', 'organic', 'catering', 'drinks', 'chocolate'],
        'subcategories' => [
            'bakery' => ['name' => 'Bakery & cakes', 'keywords' => ['cake', 'bread', 'bakery', 'pastry', 'cupcakes']],
            'groceries' => ['name' => 'Groceries & spices', 'keywords' => ['grocery', 'spices', 'sauce', 'rice', 'organic']],
            'drinks' => ['name' => 'Drinks, coffee & tea', 'keywords' => ['coffee', 'tea', 'juice', 'drinks']],
        ]],
    'beauty' => ['name' => 'Beauty & Personal Care', 'type' => 'product',
        'keywords' => ['beauty', 'makeup', 'skincare', 'cosmetics', 'perfume', 'fragrance', 'hair', 'wigs', 'nail', 'shampoo', 'lotion'],
        'subcategories' => [
            'skincare-makeup' => ['name' => 'Skincare & make-up', 'keywords' => ['skincare', 'makeup', 'cosmetics', 'lotion']],
            'hair' => ['name' => 'Hair & wigs', 'keywords' => ['hair', 'wigs', 'shampoo', 'extensions']],
            'fragrance' => ['name' => 'Fragrance', 'keywords' => ['perfume', 'fragrance', 'cologne']],
        ]],
    'health' => ['name' => 'Health & Wellness', 'type' => 'product',
        'keywords' => ['health', 'wellness', 'vitamins', 'supplements', 'fitness', 'yoga', 'massage', 'therapy', 'herbal', 'medical'],
        'subcategories' => [
            'supplements' => ['name' => 'Vitamins & supplements', 'keywords' => ['vitamins', 'supplements', 'herbal']],
            'fitness-wellbeing' => ['name' => 'Fitness & wellbeing', 'keywords' => ['fitness', 'yoga', 'massage', 'therapy']],
        ]],
    'sports' => ['name' => 'Sports & Leisure', 'type' => 'product',
        'keywords' => ['sports', 'football', 'gym', 'cycling', 'bike', 'running', 'camping', 'fishing', 'golf', 'fitness equipment'],
        'subcategories' => [
            'team-sports' => ['name' => 'Team sports', 'keywords' => ['football', 'cricket', 'rugby', 'basketball']],
            'cycling-outdoor' => ['name' => 'Cycling & outdoor', 'keywords' => ['cycling', 'bike', 'camping', 'fishing', 'hiking']],
        ]],
    'kids' => ['name' => 'Baby, Kids & Toys', 'type' => 'product',
        'keywords' => ['baby', 'kids', 'children', 'toys', 'toy', 'nursery', 'pram', 'stroller', 'school uniform', 'games'],
        'subcategories' => [
            'toys-games' => ['name' => 'Toys & games', 'keywords' => ['toys', 'toy', 'games', 'puzzle', 'lego']],
            'baby' => ['name' => 'Baby & nursery', 'keywords' => ['baby', 'nursery', 'pram', 'stroller']],
        ]],
    'pets' => ['name' => 'Pets', 'type' => 'product',
        'keywords' => ['pet', 'pets', 'dog', 'cat', 'puppy', 'kitten', 'aquarium', 'pet food', 'leash'],
        'subcategories' => [
            'pet-supplies' => ['name' => 'Pet food & supplies', 'keywords' => ['pet food', 'leash', 'collar', 'cage', 'aquarium']],
        ]],
    'vehicles' => ['name' => 'Vehicles & Parts', 'type' => 'product',
        'keywords' => ['car', 'cars', 'van', 'motorbike', 'motorcycle', 'tyres', 'tires', 'spare parts', 'car parts', 'accessories for cars', 'vehicle'],
        'subcategories' => [
            'car-parts' => ['name' => 'Car parts & accessories', 'keywords' => ['spare parts', 'car parts', 'tyres', 'tires', 'alloys']],
            'vehicles-for-sale' => ['name' => 'Vehicles for sale', 'keywords' => ['car', 'van', 'motorbike', 'motorcycle']],
        ]],
    'office-industrial' => ['name' => 'Office, Industrial & Building', 'type' => 'product',
        'keywords' => ['office', 'stationery', 'printer', 'industrial', 'machinery', 'building materials', 'cement', 'timber', 'safety equipment', 'workwear', 'wholesale', 'bulk'],
        'subcategories' => [
            'office-supplies' => ['name' => 'Office & stationery', 'keywords' => ['stationery', 'printer', 'paper', 'desk']],
            'building-materials' => ['name' => 'Building materials & tools', 'keywords' => ['building materials', 'cement', 'timber', 'tools', 'paint']],
        ]],
    'books-media' => ['name' => 'Books, Music & Film', 'type' => 'product',
        'keywords' => ['book', 'books', 'ebook', 'novel', 'guide', 'magazine', 'music', 'cd', 'vinyl', 'dvd', 'film', 'audiobook', 'publication'],
        'subcategories' => [
            'ebooks' => ['name' => 'Ebooks & guides', 'keywords' => ['ebook', 'guide', 'pdf', 'epub', 'audiobook']],
            'printed-books' => ['name' => 'Printed books', 'keywords' => ['book', 'books', 'novel', 'paperback', 'hardback']],
            'music-film' => ['name' => 'Music & film', 'keywords' => ['music', 'cd', 'vinyl', 'dvd', 'film']],
        ]],
    'images-media' => ['name' => 'Photos, Images & Video', 'type' => 'digital',
        'keywords' => ['photo', 'photos', 'photograph', 'photography', 'image', 'images', 'stock', 'picture', 'pictures', 'footage', 'video', 'clip art', 'illustration', 'vector', 'wallpaper', 'print'],
        'subcategories' => [
            'stock-photos' => ['name' => 'Stock photos', 'keywords' => ['photo', 'photos', 'photograph', 'stock', 'picture', 'pictures']],
            'video-footage' => ['name' => 'Video & footage', 'keywords' => ['video', 'footage', 'clip', 'animation']],
            'illustrations' => ['name' => 'Illustrations & vectors', 'keywords' => ['illustration', 'vector', 'clip art', 'icon', 'icons']],
        ]],
    'software-digital' => ['name' => 'Software & Digital Products', 'type' => 'digital',
        'keywords' => ['software', 'app', 'plugin', 'template', 'templates', 'theme', 'script', 'course', 'download', 'digital', 'spreadsheet', 'font', 'preset', 'saas', 'website template'],
        'subcategories' => [
            'software-apps' => ['name' => 'Software & apps', 'keywords' => ['software', 'app', 'plugin', 'script', 'saas']],
            'templates' => ['name' => 'Templates & themes', 'keywords' => ['template', 'templates', 'theme', 'spreadsheet', 'preset', 'font']],
            'online-courses' => ['name' => 'Courses & digital downloads', 'keywords' => ['course', 'download', 'digital', 'training pack']],
        ]],
    'art-crafts' => ['name' => 'Art, Crafts & Handmade', 'type' => 'product',
        'keywords' => ['art', 'artwork', 'painting', 'craft', 'crafts', 'handmade', 'pottery', 'sculpture', 'knitting', 'candles', 'gift', 'gifts', 'custom'],
        'subcategories' => [
            'artwork' => ['name' => 'Paintings & artwork', 'keywords' => ['painting', 'artwork', 'sculpture', 'prints']],
            'handmade' => ['name' => 'Handmade & gifts', 'keywords' => ['handmade', 'craft', 'crafts', 'pottery', 'gift', 'gifts', 'knitting']],
        ]],
    'services' => ['name' => 'Professional Services', 'type' => 'service',
        'keywords' => ['service', 'services', 'consulting', 'consultant', 'accountant', 'accounting', 'legal', 'solicitor', 'freelance', 'marketing', 'design', 'designer', 'developer', 'web design', 'translation', 'writing', 'copywriting', 'tutoring', 'bookkeeping', 'photographer'],
        'subcategories' => [
            'business-services' => ['name' => 'Accounting, legal & consulting', 'keywords' => ['accountant', 'accounting', 'bookkeeping', 'legal', 'solicitor', 'consulting', 'consultant']],
            'creative-services' => ['name' => 'Design, writing & marketing', 'keywords' => ['design', 'designer', 'logo', 'writing', 'copywriting', 'marketing', 'seo', 'photographer', 'video editing']],
            'it-services' => ['name' => 'Web & IT services', 'keywords' => ['developer', 'web design', 'website', 'it support', 'app development', 'hosting']],
            'translation-tutoring' => ['name' => 'Translation & tutoring', 'keywords' => ['translation', 'translator', 'tutoring', 'tutor', 'lessons']],
        ]],
    'home-trades' => ['name' => 'Home & Trade Services', 'type' => 'service',
        'keywords' => ['plumber', 'plumbing', 'electrician', 'electrical', 'builder', 'building work', 'cleaning', 'cleaner', 'painter', 'decorator', 'gardener', 'landscaping', 'removals', 'handyman', 'roofing', 'carpenter', 'repairs', 'locksmith'],
        'subcategories' => [
            'cleaning' => ['name' => 'Cleaning', 'keywords' => ['cleaning', 'cleaner', 'laundry', 'carpet cleaning']],
            'repairs-trades' => ['name' => 'Plumbing, electrical & repairs', 'keywords' => ['plumber', 'plumbing', 'electrician', 'electrical', 'handyman', 'repairs', 'locksmith', 'roofing']],
            'building-decorating' => ['name' => 'Building & decorating', 'keywords' => ['builder', 'building work', 'painter', 'decorator', 'carpenter', 'landscaping']],
            'removals' => ['name' => 'Removals & delivery', 'keywords' => ['removals', 'delivery', 'courier', 'man and van']],
        ]],
    'events-travel' => ['name' => 'Events, Travel & Hospitality', 'type' => 'service',
        'keywords' => ['event', 'events', 'wedding', 'party', 'catering', 'dj', 'venue', 'hire', 'travel', 'tour', 'tours', 'holiday', 'hotel', 'accommodation', 'flights', 'taxi'],
        'subcategories' => [
            'event-services' => ['name' => 'Weddings, parties & hire', 'keywords' => ['wedding', 'party', 'dj', 'hire', 'decorations', 'catering']],
            'travel-tours' => ['name' => 'Travel, tours & stays', 'keywords' => ['travel', 'tour', 'tours', 'holiday', 'hotel', 'accommodation', 'taxi']],
        ]],
    'education' => ['name' => 'Education & Training', 'type' => 'service',
        'keywords' => ['training', 'course', 'courses', 'class', 'classes', 'lessons', 'coaching', 'tutor', 'school', 'workshop', 'certification', 'driving lessons'],
        'subcategories' => [
            'classes-lessons' => ['name' => 'Classes & lessons', 'keywords' => ['class', 'classes', 'lessons', 'tutor', 'driving lessons']],
            'coaching-training' => ['name' => 'Coaching & professional training', 'keywords' => ['coaching', 'training', 'workshop', 'certification']],
        ]],
    'other' => ['name' => 'Other', 'type' => 'product', 'keywords' => [], 'subcategories' => []],
];

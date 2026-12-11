<?php

/*
| The platform's picture library for the industry templates (config/theme_presets.php), and the sample
| catalogue an empty store can import with a template.
|
| Per industry: "hero" (wide banners, 1536×1024), "scene" (square lifestyle / detail shots, 1024×1024) and
| "products" (the sample catalogue; product N's photo is "{industry}/product-N", 1024×1024).
| A picture's key is "{industry}/{role}-{n}" and its file is public/stock/{key}.webp (.jpg / .png also read).
|
| Only pictures whose file exists are used: without a file a template looks as it did before (the store's
| own product photos fill in). Files are made by `php artisan stock:generate` from the "style" + each
| entry's "prompt", or dropped in by hand under the same name. "alt" is the image's alt text (English: it
| is shown on the storefront). Sample product copy is English for the same reason.
*/

$p = fn (string $title, float $price, string $type, string $collection, string $text, ?float $compare = null) => [
    'title' => $title, 'price' => $price, 'compare_at_price' => $compare, 'type' => $type, 'collection' => $collection, 'description' => $text,
];
$i = fn (string $alt, string $prompt) => ['alt' => $alt, 'prompt' => $prompt];

return [
    // Folder of the files and the URL they are served under
    'path' => public_path('stock'),
    'url' => '/stock',

    // Template card screenshots: public/stock/screens/{preset key}.webp and {preset key}-mobile.webp
    'screens' => 'screens',

    // OpenAI key `php artisan stock:generate` makes the pictures with (developer machines only)
    'openai_key' => env('STOCK_OPENAI_KEY'),

    'industries' => [
        'jewelry' => [
            'style' => 'editorial fine jewelry photography, warm ivory and champagne palette, soft natural window light, shallow depth of field, quiet luxury',
            'hero' => [
                $i('Gold necklaces layered on a model', 'close crop of a woman\'s neck and collarbone wearing three delicate layered gold necklaces, cream knit top, negative space on the left'),
                $i('Gold rings and earrings on travertine', 'still life of gold hoop earrings and stacking rings on a travertine block with a linen cloth, long soft shadows, negative space on the right'),
                $i('Hand wearing stacked gold rings', 'elegant hand resting on ivory silk wearing stacked thin gold rings and a fine chain bracelet, negative space above'),
            ],
            'scene' => [
                $i('Gold huggie earrings worn', 'side profile ear with small gold huggie hoop earrings, hair tucked back'),
                $i('Pearl pendant necklace', 'freshwater pearl pendant on a fine gold chain lying on ivory silk'),
                $i('Jewelry gift box with ribbon', 'small cream jewelry gift box with ribbon, open, a gold ring inside'),
                $i('Stack of gold bracelets', 'wrist wearing a stack of thin gold bangles and a chain bracelet, linen sleeve'),
                $i('Sterling silver chain detail', 'macro detail of a polished sterling silver chain on grey stone'),
                $i('Jeweller polishing a ring', 'hands of a jeweller polishing a gold ring at a wooden workbench, tools softly blurred'),
            ],
            'products' => [
                $p('Classic Gold Huggie Hoops', 38, 'Earrings', 'Earrings', '18K gold plated over 925 sterling silver. Hypoallergenic and made for everyday wear.'),
                $p('Layered Paperclip Chain Necklace', 58, 'Necklaces', 'Necklaces', 'A two-strand paperclip chain in 18K gold plating, adjustable from 40 to 45 cm.', 72),
                $p('Freshwater Pearl Pendant', 49, 'Necklaces', 'Necklaces', 'A single freshwater pearl on a fine gold chain. Every pearl is slightly different.'),
                $p('Slim Stacking Ring Set', 42, 'Rings', 'Rings', 'Three slim bands to wear together or apart, in 18K gold plated sterling silver.'),
                $p('Signet Pinky Ring', 46, 'Rings', 'Rings', 'A softly rounded signet with a brushed face. Engraving-ready.'),
                $p('Fine Chain Bracelet', 34, 'Bracelets', 'Bracelets', 'A barely-there chain with an extender, finished in thick 18K gold plating.'),
                $p('Sterling Silver Stud Earrings', 28, 'Earrings', 'Earrings', 'Solid 925 sterling silver ball studs, polished by hand.'),
                $p('Tennis Bracelet', 89, 'Bracelets', 'Bracelets', 'Hand-set cubic zirconia stones on a flexible gold plated band.', 110),
            ],
        ],
        'fashion' => [
            'style' => 'modern fashion editorial photography, neutral beige and off-white palette, soft daylight, minimal studio or city setting',
            'hero' => [
                $i('Woman in a camel coat walking', 'woman in a long camel wool coat walking past a pale concrete wall, face turned away, negative space on the left'),
                $i('Folded knitwear in neutral tones', 'stack of folded knit sweaters in cream, oat and charcoal on a wooden bench, linen backdrop, negative space on the right'),
                $i('Clothing rail with linen shirts', 'minimal clothing rail with linen shirts and trousers in neutral tones, sunlit white room'),
            ],
            'scene' => [
                $i('Leather tote bag detail', 'tan leather tote bag on a stone step, close crop'),
                $i('White sneakers on concrete', 'pair of clean white leather sneakers on pale concrete'),
                $i('Linen shirt texture', 'close detail of a white linen shirt collar and buttons'),
                $i('Model in wide-leg trousers', 'waist-down crop of a person in wide-leg cream trousers and loafers'),
                $i('Knit sweater sleeve detail', 'close crop of an oat ribbed knit sweater sleeve and hand'),
                $i('Denim jacket on a chair', 'blue denim jacket draped over a wooden chair, soft light'),
            ],
            'products' => [
                $p('Relaxed Linen Shirt', 68, 'Shirts', 'Tops', 'Garment-washed European linen with a relaxed fit and mother-of-pearl buttons.'),
                $p('Merino Crewneck Sweater', 96, 'Knitwear', 'Tops', 'Fine-gauge merino wool that stays soft wash after wash.', 120),
                $p('Wide-Leg Trousers', 84, 'Trousers', 'Bottoms', 'High-rise, pleated and cut from a fluid twill that drapes beautifully.'),
                $p('Straight Leg Jeans', 79, 'Denim', 'Bottoms', 'Rigid-look organic cotton denim with just enough stretch.'),
                $p('Wool Blend Overcoat', 189, 'Outerwear', 'Outerwear', 'A long, softly structured coat in a wool blend with a full lining.', 240),
                $p('Everyday Leather Tote', 129, 'Bags', 'Accessories', 'Full-grain leather with an inside pocket. Fits a 15-inch laptop.'),
                $p('Minimal Leather Sneakers', 110, 'Shoes', 'Accessories', 'Clean leather uppers on a stitched rubber sole.'),
                $p('Organic Cotton Tee', 32, 'T-Shirts', 'Tops', 'Heavyweight organic cotton with a neat neckline that keeps its shape.'),
            ],
        ],
        'beauty' => [
            'style' => 'clean skincare and beauty product photography, soft blush, sand and white palette, diffused light, water and stone textures',
            'hero' => [
                $i('Skincare bottles on stone with water', 'unbranded skincare bottles and a jar on a wet beige stone slab with ripples of water, negative space on the left'),
                $i('Woman applying face cream', 'close crop of a woman with glowing skin applying cream to her cheek, eyes closed, soft backdrop, negative space on the right'),
                $i('Serum dropper with botanical shadows', 'glass serum dropper bottle on a pale plinth with soft leaf shadows across the wall'),
            ],
            'scene' => [
                $i('Cream texture swatch', 'macro swatch of white face cream on a beige surface'),
                $i('Serum drops on glass', 'golden serum drops on a glass plate, backlit'),
                $i('Lipsticks in nude shades', 'row of unbranded lipsticks in nude and rose shades'),
                $i('Bathroom shelf with skincare', 'bright bathroom shelf with unbranded skincare bottles and a folded towel'),
                $i('Hands with body lotion', 'hands massaging body lotion, soft light'),
                $i('Botanical ingredients', 'flat lay of chamomile flowers, aloe leaf and oat on linen'),
            ],
            'products' => [
                $p('Hydrating Face Serum', 36, 'Serums', 'Skincare', 'Hyaluronic acid and vitamin B5 for plump, calm skin. Fragrance-free.'),
                $p('Gentle Cream Cleanser', 24, 'Cleansers', 'Skincare', 'A non-foaming cleanser that removes the day without stripping.'),
                $p('Daily Moisturiser SPF 30', 32, 'Moisturisers', 'Skincare', 'Lightweight daily hydration with broad-spectrum protection.'),
                $p('Vitamin C Brightening Drops', 42, 'Serums', 'Skincare', 'A stable 10% vitamin C for a more even, brighter look.', 52),
                $p('Overnight Repair Cream', 44, 'Moisturisers', 'Skincare', 'A rich night cream with ceramides and squalane.'),
                $p('Tinted Lip Balm', 14, 'Lips', 'Makeup', 'Sheer colour and all-day comfort in three shades.'),
                $p('Nourishing Body Oil', 29, 'Body', 'Body', 'A fast-absorbing blend of jojoba and sweet almond oils.'),
                $p('The Starter Set', 79, 'Sets', 'Sets', 'Cleanser, serum and moisturiser in travel-friendly sizes.', 96),
            ],
        ],
        'home' => [
            'style' => 'warm scandinavian interior photography, natural wood, linen and ceramic, soft morning light, calm earthy palette',
            'hero' => [
                $i('Living room with linen sofa', 'calm living room with an oat linen sofa, oak coffee table and ceramic vase, morning light, negative space on the left wall'),
                $i('Ceramic tableware on an oak table', 'handmade ceramic plates, bowls and cups on an oak dining table with a linen runner, negative space on the right'),
                $i('Bedroom with linen bedding', 'serene bedroom with rumpled natural linen bedding and a wooden bedside table'),
            ],
            'scene' => [
                $i('Stoneware mugs on a shelf', 'stack of stoneware mugs on an oak shelf'),
                $i('Scented candle on a tray', 'lit candle in an amber glass on a marble tray'),
                $i('Throw blanket on an armchair', 'wool throw blanket draped over a bouclé armchair'),
                $i('Glass vase with dried flowers', 'ribbed glass vase with dried grasses on a windowsill'),
                $i('Linen cushions', 'pile of linen cushions in sand and terracotta'),
                $i('Wooden kitchen utensils', 'wooden kitchen utensils and a ceramic jug on a stone counter'),
            ],
            'products' => [
                $p('Stoneware Mug Set of 2', 34, 'Tableware', 'Kitchen & Dining', 'Hand-glazed stoneware mugs. Dishwasher and microwave safe.'),
                $p('Washed Linen Duvet Cover', 139, 'Bedding', 'Bedroom', 'Stone-washed European flax linen that gets softer with every wash.', 170),
                $p('Soy Wax Candle — Cedar & Amber', 28, 'Candles', 'Living', 'Hand-poured soy wax with a cotton wick. Burns for about 45 hours.'),
                $p('Wool Throw Blanket', 89, 'Throws', 'Living', 'A generous herringbone throw woven from recycled wool.'),
                $p('Ribbed Glass Vase', 38, 'Decor', 'Living', 'Mouth-blown ribbed glass, 24 cm tall.'),
                $p('Linen Cushion Cover', 29, 'Cushions', 'Living', 'A 50 × 50 cm cover in heavyweight linen with a hidden zip.'),
                $p('Oak Serving Board', 46, 'Kitchen', 'Kitchen & Dining', 'Solid oak with a hand-oiled finish, made to be used every day.'),
                $p('Ceramic Dinner Plate Set of 4', 64, 'Tableware', 'Kitchen & Dining', 'Matte-glazed plates with a softly irregular rim.'),
            ],
        ],
        'electronics' => [
            'style' => 'sleek consumer technology product photography, dark graphite and cool grey palette, crisp studio lighting, subtle reflections, unbranded devices',
            'hero' => [
                $i('Wireless headphones on a dark surface', 'matte black over-ear wireless headphones on a graphite surface with a rim light, negative space on the left'),
                $i('Minimal desk setup', 'minimal desk setup with a laptop, mechanical keyboard and desk lamp at dusk, negative space on the right'),
                $i('Smartwatch on a wrist', 'close crop of a wrist wearing a black smartwatch, dark sleeve, dark background'),
            ],
            'scene' => [
                $i('Wireless earbuds in a case', 'white wireless earbuds in an open charging case on grey stone'),
                $i('Phone on a wireless charger', 'smartphone resting on a round wireless charging pad'),
                $i('Portable speaker outdoors', 'small fabric-covered portable speaker on a wooden table'),
                $i('USB-C cable and power bank', 'braided cable and a slim power bank, top-down'),
                $i('Mechanical keyboard detail', 'macro detail of mechanical keyboard keycaps'),
                $i('Laptop sleeve and accessories', 'felt laptop sleeve with a mouse and charger, top-down'),
            ],
            'products' => [
                $p('Wireless Noise-Cancelling Headphones', 149, 'Audio', 'Audio', 'Up to 40 hours of listening with adaptive noise cancelling.', 189),
                $p('True Wireless Earbuds', 69, 'Audio', 'Audio', 'Pocket-sized case, 28 hours total battery and IPX4 sweat resistance.'),
                $p('Portable Bluetooth Speaker', 59, 'Audio', 'Audio', 'Room-filling sound, 16-hour battery, waterproof to IP67.'),
                $p('Magnetic Wireless Charger', 32, 'Charging', 'Charging', '15W fast wireless charging with a soft-touch finish.'),
                $p('20,000 mAh Power Bank', 45, 'Charging', 'Charging', 'Charges a phone four times over. USB-C in and out at 30W.'),
                $p('Braided USB-C Cable 2 m', 16, 'Cables', 'Charging', 'Reinforced braided nylon, rated for 100W charging.'),
                $p('Compact Mechanical Keyboard', 89, 'Keyboards', 'Desk', '75% layout with hot-swappable switches and white backlight.'),
                $p('Fitness Smartwatch', 119, 'Wearables', 'Wearables', 'Heart rate, sleep and GPS tracking with a week of battery.', 149),
            ],
        ],
        'food' => [
            'style' => 'appetising food and drink photography, natural daylight, rustic wood and stone surfaces, warm earthy palette, unbranded packaging',
            'hero' => [
                $i('Pour-over coffee being brewed', 'pour-over coffee being brewed into a glass carafe on a wooden counter with steam, negative space on the left'),
                $i('Loose leaf tea and teapot', 'cast iron teapot, cups and loose leaf tea on a dark wooden table, negative space on the right'),
                $i('Granola, honey and fruit on a table', 'breakfast table with granola bowls, honey jar and fresh fruit, top-down'),
            ],
            'scene' => [
                $i('Roasted coffee beans', 'macro of roasted coffee beans in a scoop'),
                $i('Chocolate bar broken in pieces', 'dark chocolate bar broken into pieces on parchment'),
                $i('Jar of honey with dipper', 'jar of golden honey with a wooden dipper'),
                $i('Olive oil bottle and bread', 'unlabelled olive oil bottle with rustic bread and olives'),
                $i('Matcha being whisked', 'matcha tea being whisked in a ceramic bowl'),
                $i('Kraft paper gift box of snacks', 'kraft gift box filled with assorted snack pouches'),
            ],
            'products' => [
                $p('House Blend Coffee Beans 340 g', 16, 'Coffee', 'Coffee', 'A balanced medium roast with notes of chocolate and hazelnut. Roasted weekly.'),
                $p('Single Origin Ethiopia 250 g', 19, 'Coffee', 'Coffee', 'Bright and floral with a citrus finish. Best as pour-over.'),
                $p('Organic Earl Grey Loose Leaf', 14, 'Tea', 'Tea', 'Black tea scented with real bergamot oil. Makes about 40 cups.'),
                $p('Ceremonial Matcha 30 g', 26, 'Tea', 'Tea', 'Stone-ground first-harvest matcha with a smooth, sweet taste.'),
                $p('Raw Wildflower Honey', 12, 'Pantry', 'Pantry', 'Unfiltered, unheated honey from small apiaries.'),
                $p('Dark Chocolate 72% Bar', 6, 'Chocolate', 'Pantry', 'Bean-to-bar chocolate made with just cocoa, cane sugar and cocoa butter.'),
                $p('Crunchy Almond Granola', 9, 'Breakfast', 'Pantry', 'Oven-baked oats with almonds, seeds and a touch of maple.'),
                $p('The Tasting Gift Box', 48, 'Gift Sets', 'Gifts', 'Coffee, tea, chocolate and honey in a ready-to-gift box.', 57),
            ],
        ],
        'health' => [
            'style' => 'bright active lifestyle and wellness photography, fresh sage green and white palette, natural light, energetic but calm',
            'hero' => [
                $i('Woman doing yoga at sunrise', 'woman in a yoga pose on a mat in a bright studio at sunrise, seen from behind, negative space on the left'),
                $i('Runner tying shoes', 'close crop of a runner tying running shoes on a park path, morning light, negative space on the right'),
                $i('Supplements and a smoothie on a counter', 'unbranded supplement jars, a green smoothie and fruit on a white kitchen counter'),
            ],
            'scene' => [
                $i('Rolled yoga mats', 'rolled yoga mats in sage and sand colours'),
                $i('Steel water bottle', 'matte steel water bottle on a gym bench'),
                $i('Resistance bands', 'set of fabric resistance bands on a wooden floor'),
                $i('Protein shake being poured', 'protein shake being poured into a glass'),
                $i('Dumbbells on a mat', 'pair of small dumbbells on an exercise mat'),
                $i('Vitamin capsules in a dish', 'capsules in a small ceramic dish beside a glass of water'),
            ],
            'products' => [
                $p('Non-Slip Yoga Mat 5 mm', 54, 'Yoga', 'Yoga', 'Natural rubber with a grippy top layer and alignment marks.'),
                $p('Insulated Water Bottle 750 ml', 28, 'Bottles', 'Accessories', 'Keeps drinks cold for 24 hours or hot for 12.'),
                $p('Fabric Resistance Band Set', 24, 'Training', 'Training', 'Three resistance levels in a soft fabric that never rolls.'),
                $p('Plant Protein — Vanilla 500 g', 34, 'Nutrition', 'Nutrition', '21 g of pea and rice protein per serving, with no added sugar.', 39),
                $p('Daily Multivitamin 60 Capsules', 22, 'Supplements', 'Nutrition', '23 essential vitamins and minerals in one daily capsule.'),
                $p('Foam Roller', 26, 'Recovery', 'Training', 'Medium-density foam for warm-ups and recovery.'),
                $p('Adjustable Dumbbell Pair', 79, 'Training', 'Training', 'Change from 2 to 10 kg per hand in seconds.'),
                $p('Cork Yoga Block', 18, 'Yoga', 'Yoga', 'Sustainably harvested cork with rounded edges.'),
            ],
        ],
        'kids' => [
            'style' => 'gentle baby and children\'s lifestyle photography, soft pastel and cream palette, bright airy nursery light, cosy and safe feeling',
            'hero' => [
                $i('Nursery with wooden toys', 'bright nursery corner with a wooden shelf of toys, a soft rug and a knitted basket, negative space on the left wall'),
                $i('Wooden toys on a play mat', 'wooden stacking toys and blocks on a cream play mat, top-down, negative space on the right'),
                $i('Folded baby clothes', 'neatly folded organic cotton baby clothes in pastel tones on a white dresser'),
            ],
            'scene' => [
                $i('Wooden rainbow stacker', 'wooden rainbow stacking toy on a white shelf'),
                $i('Knitted baby blanket', 'folded knitted baby blanket in oatmeal'),
                $i('Plush bunny toy', 'soft plush bunny sitting on a bed'),
                $i('Children\'s picture books', 'small stack of picture books with plain covers'),
                $i('Silicone baby tableware', 'silicone baby bowl, spoon and cup in sage green'),
                $i('Baby shoes', 'tiny soft leather baby shoes on linen'),
            ],
            'products' => [
                $p('Wooden Rainbow Stacker', 32, 'Wooden Toys', 'Toys', 'Seven hand-painted arches in beech wood with water-based paint.'),
                $p('Organic Cotton Bodysuit 3-Pack', 29, 'Clothing', 'Clothing', 'GOTS-certified organic cotton with envelope shoulders.'),
                $p('Knitted Baby Blanket', 46, 'Blankets', 'Nursery', 'A breathable cotton knit, 80 × 100 cm.', 56),
                $p('Plush Bunny', 24, 'Soft Toys', 'Toys', 'Embroidered features and a soft body, safe from birth.'),
                $p('Silicone Mealtime Set', 26, 'Feeding', 'Feeding', 'Suction bowl, spoon and cup in food-grade silicone.'),
                $p('Wooden Building Blocks 50 pcs', 38, 'Wooden Toys', 'Toys', 'Smooth natural and coloured blocks in a cotton bag.'),
                $p('Soft Sole Baby Shoes', 28, 'Shoes', 'Clothing', 'Flexible leather soles for first steps.'),
                $p('Muslin Swaddle Set of 3', 34, 'Swaddles', 'Nursery', 'Large, airy muslin squares that soften with every wash.'),
            ],
        ],
        'pets' => [
            'style' => 'warm pet lifestyle photography, cosy home setting, natural light, soft neutral palette with a terracotta accent',
            'hero' => [
                $i('Dog resting on a bed at home', 'golden retriever resting on a round dog bed in a sunlit living room, negative space on the left'),
                $i('Cat on a window perch', 'tabby cat sitting on a window perch looking outside, negative space on the right'),
                $i('Dog walking on a leash in a park', 'small dog walking on a leash along a park path, seen from behind, autumn light'),
            ],
            'scene' => [
                $i('Leather dog collar and leash', 'leather dog collar and leash on a wooden bench'),
                $i('Ceramic pet bowl with food', 'ceramic pet bowl with kibble on a mat'),
                $i('Cat playing with a toy', 'cat batting a feather toy'),
                $i('Dog chew toys', 'natural rubber and rope dog toys on a rug'),
                $i('Dog treats in a jar', 'glass jar of dog biscuits'),
                $i('Dog wearing a harness', 'close crop of a dog wearing a padded harness'),
            ],
            'products' => [
                $p('Orthopaedic Dog Bed', 79, 'Beds', 'Dogs', 'Memory foam base with a removable, washable cover.', 95),
                $p('Leather Dog Collar', 32, 'Collars', 'Dogs', 'Vegetable-tanned leather with solid brass hardware.'),
                $p('Padded Walking Harness', 38, 'Harnesses', 'Dogs', 'No-pull design with reflective trim and two lead points.'),
                $p('Rope Leash 1.5 m', 26, 'Leashes', 'Dogs', 'Hand-spliced cotton rope with a locking carabiner.'),
                $p('Ceramic Pet Bowl', 22, 'Bowls', 'Feeding', 'Weighted stoneware that stays put. Dishwasher safe.'),
                $p('Natural Chicken Treats 200 g', 9, 'Treats', 'Feeding', 'Air-dried, single-ingredient treats.'),
                $p('Feather Wand Cat Toy', 12, 'Toys', 'Cats', 'A flexible wand that keeps indoor cats moving.'),
                $p('Window Cat Perch', 44, 'Furniture', 'Cats', 'Strong suction mounts hold cats up to 15 kg.'),
            ],
        ],
        'gifts' => [
            'style' => 'charming gift and stationery photography, kraft paper, ribbon and dried flowers, warm festive but tasteful palette, soft daylight',
            'hero' => [
                $i('Hands wrapping a gift', 'hands tying a ribbon on a kraft paper gift with dried flowers on a wooden table, negative space on the left'),
                $i('Curated gift boxes', 'open gift boxes filled with a candle, card and small treats, top-down, negative space on the right'),
                $i('Stationery flat lay', 'flat lay of notebooks, pens and greeting cards on a cream desk'),
            ],
            'scene' => [
                $i('Greeting cards on a stand', 'letterpress greeting cards with plain designs on a small stand'),
                $i('Linen-bound notebook', 'linen-bound notebook with a brass pen'),
                $i('Wrapped gifts with ribbon', 'stack of wrapped gifts with velvet ribbon'),
                $i('Art print in a frame', 'abstract art print in an oak frame leaning on a wall'),
                $i('Enamel mug with flowers', 'enamel mug holding small wildflowers'),
                $i('Scented candle gift set', 'candle and matches gift set in a box'),
            ],
            'products' => [
                $p('The Cosy Night In Gift Box', 58, 'Gift Boxes', 'Gift Boxes', 'A candle, hot chocolate and wool socks, boxed and ready to give.', 68),
                $p('Linen Notebook A5', 18, 'Notebooks', 'Stationery', '160 dotted pages bound in natural linen. Lies flat.'),
                $p('Letterpress Card Set of 6', 16, 'Cards', 'Stationery', 'Six cards printed by hand on cotton paper, with envelopes.'),
                $p('Brass Ballpoint Pen', 34, 'Pens', 'Stationery', 'Solid brass that ages beautifully. Refillable.'),
                $p('Abstract Art Print A3', 29, 'Prints', 'Home', 'Giclée printed on 230 gsm archival paper. Frame not included.'),
                $p('Enamel Mug', 14, 'Mugs', 'Home', 'A classic enamel mug for desks, campsites and gardens.'),
                $p('Wrapping Paper & Ribbon Kit', 12, 'Wrapping', 'Gift Wrap', 'Three sheets of recycled paper, ribbon and tags.'),
                $p('Personalised Leather Keyring', 22, 'Personalised', 'Personalised', 'Embossed with up to three initials.'),
            ],
        ],
        'outdoor' => [
            'style' => 'rugged outdoor and gear photography, forest green, slate and earth palette, natural overcast light, authentic and durable feeling',
            'hero' => [
                $i('Tent beside a mountain lake', 'small tent pitched beside a mountain lake at dawn with mist, negative space in the sky on the left'),
                $i('Camping gear laid out', 'camping gear laid out on a wooden deck: backpack, stove, enamel mug, headlamp, top-down, negative space on the right'),
                $i('Hands working with tools in a workshop', 'hands using a hand tool at a workbench in a tidy workshop, tools on the wall softly blurred'),
            ],
            'scene' => [
                $i('Hiking backpack on a rock', 'hiking backpack resting on a rock on a trail'),
                $i('Camping stove with a pot', 'compact camping stove with a steaming pot'),
                $i('Hiking boots on a trail', 'worn hiking boots on a muddy trail, close crop'),
                $i('Tool roll with wrenches', 'canvas tool roll with wrenches on a workbench'),
                $i('Headlamp and map', 'headlamp, compass and folded map on a table'),
                $i('Car boot with organiser', 'open car boot with a neatly packed gear organiser'),
            ],
            'products' => [
                $p('2-Person Backpacking Tent', 189, 'Tents', 'Camping', 'A freestanding 3-season tent that weighs 1.9 kg and pitches in minutes.', 229),
                $p('35 L Hiking Backpack', 96, 'Backpacks', 'Hiking', 'Ventilated back panel, rain cover and hip-belt pockets.'),
                $p('Compact Camping Stove', 42, 'Cooking', 'Camping', 'Boils a litre in under four minutes. Folds to pocket size.'),
                $p('Rechargeable Headlamp 400 lm', 34, 'Lighting', 'Camping', 'USB-C rechargeable with a red night mode. IPX6.'),
                $p('Insulated Enamel Mug', 18, 'Cooking', 'Camping', 'Double-wall steel with an enamel finish.'),
                $p('24-Piece Ratchet Wrench Set', 58, 'Tools', 'Tools', 'Chrome vanadium steel in a canvas tool roll.'),
                $p('Car Boot Organiser', 36, 'Car Accessories', 'Car', 'Collapsible, with non-slip base and tie-down straps.'),
                $p('Merino Hiking Socks 2-Pack', 24, 'Clothing', 'Hiking', 'Cushioned merino blend that stays fresh for days.'),
            ],
        ],
        'b2b' => [
            'style' => 'clean industrial and wholesale business photography, blue-grey and white palette, bright even light, organised and trustworthy feeling',
            'hero' => [
                $i('Organised warehouse aisle', 'bright, tidy warehouse aisle with stacked cartons on shelving, negative space on the left'),
                $i('Cartons on a pallet ready to ship', 'neatly stacked plain cartons on a pallet in a loading area, negative space on the right'),
                $i('Quality inspector checking a product', 'gloved hands inspecting a product with a checklist on a clean factory table'),
            ],
            'scene' => [
                $i('Factory production line', 'clean, modern factory production line, no people in focus'),
                $i('Stacked plain cartons', 'stack of plain cardboard cartons, close crop'),
                $i('Handshake over a desk', 'handshake over a desk with product samples'),
                $i('Product samples on a table', 'assorted unbranded product samples laid out on a white table'),
                $i('Container port at dusk', 'shipping containers at a port at dusk'),
                $i('Packaging and labelling station', 'packing station with tape, labels and boxes'),
            ],
            'products' => [
                $p('Stainless Steel Tumbler 500 ml — Case of 24', 132, 'Drinkware', 'Drinkware', 'Double-wall vacuum tumblers. Custom logo available from 240 units.'),
                $p('Canvas Tote Bag — Pack of 50', 95, 'Bags', 'Bags', '12 oz natural cotton canvas totes, ready for printing.'),
                $p('Kraft Mailer Box — Pack of 100', 78, 'Packaging', 'Packaging', 'Self-locking corrugated mailer boxes, 25 × 20 × 8 cm.'),
                $p('Bamboo Cutlery Set — Case of 100', 110, 'Kitchen', 'Kitchen', 'Reusable bamboo cutlery in a cotton pouch.'),
                $p('LED Desk Lamp — Carton of 12', 168, 'Lighting', 'Lighting', 'Dimmable LED lamps with USB charging port. CE and RoHS certified.'),
                $p('Microfibre Cloth — Pack of 200', 64, 'Cleaning', 'Cleaning', '300 gsm microfibre cloths in assorted colours.'),
                $p('Glass Storage Jar — Case of 48', 124, 'Kitchen', 'Kitchen', 'Borosilicate jars with bamboo lids, 500 ml.'),
                $p('Sample Kit', 29, 'Samples', 'Samples', 'One of each best seller, credited against your first bulk order.'),
            ],
        ],
    ],
];

<?php
/** Read-only, shop-bound catalogue projection. No caller-selected SQL, tables, shop or language. */
class EcconnectCatalog
{
    const MAX_RELATIONS = 500;

    private $shopId;
    private $langId;
    private $db;

    public function __construct($shopId)
    {
        $this->shopId = (int) $shopId;
        $this->langId = (int) Configuration::get('PS_LANG_DEFAULT', null, null, $this->shopId);
        $this->db = Db::getInstance(_PS_USE_SQL_SLAVE_);
        if ($this->shopId <= 0 || $this->langId <= 0) {
            throw new RuntimeException('catalog_unavailable');
        }
    }

    private function table($name)
    {
        return '`' . bqSQL(_DB_PREFIX_ . $name) . '`';
    }

    private function rows($query, $maximum = null)
    {
        $rows = $this->db->executeS($query);
        if (!is_array($rows)) {
            throw new RuntimeException('catalog_unavailable');
        }
        if ($maximum !== null && count($rows) > $maximum) {
            throw new RuntimeException('product_too_large');
        }
        return $rows;
    }

    private function related($query)
    {
        return $this->rows($query . ' LIMIT ' . (self::MAX_RELATIONS + 1), self::MAX_RELATIONS);
    }

    private function quantity($productId, $attributeId = 0)
    {
        // Native stock resolution supports shared stock and shop groups.
        return (int) StockAvailable::getQuantityAvailableByProduct((int) $productId, (int) $attributeId, $this->shopId);
    }

    private function context()
    {
        $currencyId = (int) Configuration::get('PS_CURRENCY_DEFAULT', null, null, $this->shopId);
        $currency = new Currency($currencyId);
        $iso = Validate::isLoadedObject($currency) ? (string) $currency->iso_code : '';
        if (!is_string($iso) || preg_match('/^[A-Z]{3}$/D', $iso) !== 1) {
            throw new RuntimeException('catalog_unavailable');
        }
        return array('language_id' => $this->langId, 'currency_iso' => $iso,
            'price_basis' => 'base_tax_excl_without_discounts');
    }

    private function coreQuery()
    {
        return 'SELECT p.`id_product` AS id,p.`reference`,p.`ean13`,p.`upc`,p.`id_manufacturer`,p.`id_supplier`,
            p.`weight`,p.`width`,p.`height`,p.`depth`,ps.`price`,ps.`active`,ps.`id_category_default`,ps.`minimal_quantity`,
            pl.`name`,pl.`description`,pl.`description_short`,pl.`meta_title`,pl.`meta_description`,pl.`link_rewrite`,
            cl.`name` AS category_name,m.`name` AS manufacturer_name,s.`name` AS supplier_name
            FROM ' . $this->table('product') . ' p
            INNER JOIN ' . $this->table('product_shop') . ' ps ON ps.`id_product`=p.`id_product` AND ps.`id_shop`=' . $this->shopId . '
            LEFT JOIN ' . $this->table('product_lang') . ' pl ON pl.`id_product`=p.`id_product` AND pl.`id_shop`=' . $this->shopId . ' AND pl.`id_lang`=' . $this->langId . '
            LEFT JOIN ' . $this->table('category_lang') . ' cl ON cl.`id_category`=ps.`id_category_default` AND cl.`id_shop`=' . $this->shopId . ' AND cl.`id_lang`=' . $this->langId . '
            LEFT JOIN ' . $this->table('manufacturer') . ' m ON m.`id_manufacturer`=p.`id_manufacturer`
            LEFT JOIN ' . $this->table('supplier') . ' s ON s.`id_supplier`=p.`id_supplier`';
    }

    private function summary($row)
    {
        $plain = html_entity_decode(strip_tags((string) $row['description_short']), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $plain = trim((string) preg_replace('/\s+/u', ' ', $plain));
        preg_match('/^.{0,500}/us', $plain, $match);
        $preview = isset($match[0]) ? $match[0] : '';
        return array('id' => (int) $row['id'], 'reference' => (string) $row['reference'],
            'base_price_tax_excl' => (string) $row['price'], 'active' => (int) $row['active'] === 1,
            'name' => (string) $row['name'], 'quantity' => $this->quantity($row['id']),
            'default_category' => array('id' => (int) $row['id_category_default'], 'name' => (string) $row['category_name']),
            'short_description_preview' => $preview, 'short_description_truncated' => strlen($preview) < strlen($plain));
    }

    public function productList($offset, $limit)
    {
        $offset = (int) $offset;
        $limit = (int) $limit;
        if ($offset < 0 || $offset > 10000 || $limit < 1 || $limit > 25) {
            throw new InvalidArgumentException('invalid_pagination');
        }
        // Do not load long descriptions while listing.
        $query = str_replace('pl.`description`,', '', $this->coreQuery());
        $rows = $this->rows($query . ' ORDER BY p.`id_product` ASC LIMIT ' . $offset . ',' . $limit);
        $total = $this->db->getValue('SELECT COUNT(*) FROM ' . $this->table('product') . ' p INNER JOIN '
            . $this->table('product_shop') . ' ps ON ps.`id_product`=p.`id_product` WHERE ps.`id_shop`=' . $this->shopId);
        if ($total === false) {
            throw new RuntimeException('catalog_unavailable');
        }
        $items = array();
        foreach ($rows as $row) {
            $items[] = $this->summary($row);
        }
        return array_merge(array('ok' => true, 'bridge' => 'ecconnect', 'read_only' => true,
            'offset' => $offset, 'limit' => $limit, 'total' => (int) $total,
            'has_more' => $offset + count($items) < (int) $total, 'items' => $items), $this->context());
    }

    public function product($productId)
    {
        if (!is_int($productId) || $productId < 1 || $productId > 2147483647) {
            throw new InvalidArgumentException('invalid_product_id');
        }
        $product = new Product($productId, false, $this->langId, $this->shopId);
        if (!Validate::isLoadedObject($product) || !$product->isAssociatedToShop($this->shopId)) {
            return null;
        }
        $category = new Category((int) $product->id_category_default, $this->langId, $this->shopId);
        $manufacturer = new Manufacturer((int) $product->id_manufacturer);
        $supplier = new Supplier((int) $product->id_supplier);
        $row = array('id' => $productId, 'reference' => $product->reference,
            'ean13' => $product->ean13, 'upc' => $product->upc,
            'id_manufacturer' => $product->id_manufacturer, 'id_supplier' => $product->id_supplier,
            'weight' => $product->weight, 'width' => $product->width, 'height' => $product->height,
            'depth' => $product->depth, 'price' => $product->price, 'active' => $product->active,
            'id_category_default' => $product->id_category_default,
            'minimal_quantity' => $product->minimal_quantity, 'name' => $product->name,
            'description' => $product->description, 'description_short' => $product->description_short,
            'meta_title' => $product->meta_title, 'meta_description' => $product->meta_description,
            'link_rewrite' => $product->link_rewrite,
            'category_name' => Validate::isLoadedObject($category) ? $category->name : '',
            'manufacturer_name' => Validate::isLoadedObject($manufacturer) ? $manufacturer->name : '',
            'supplier_name' => Validate::isLoadedObject($supplier) ? $supplier->name : '');
        $item = $this->summary($row);
        $item['ean13'] = (string) $row['ean13'];
        $item['upc'] = (string) $row['upc'];
        $item['description_html'] = (string) $row['description'];
        $item['short_description_html'] = (string) $row['description_short'];
        $item['seo'] = array('title' => (string) $row['meta_title'], 'description' => (string) $row['meta_description'], 'slug' => (string) $row['link_rewrite']);
        $item['manufacturer'] = array('id' => (int) $row['id_manufacturer'], 'name' => (string) $row['manufacturer_name']);
        $item['supplier'] = array('id' => (int) $row['id_supplier'], 'name' => (string) $row['supplier_name']);
        $item['minimal_quantity'] = (int) $row['minimal_quantity'];
        $item['dimensions'] = array('width' => (string) $row['width'], 'height' => (string) $row['height'],
            'depth' => (string) $row['depth'], 'weight' => (string) $row['weight'],
            'dimension_unit' => (string) Configuration::get('PS_DIMENSION_UNIT'), 'weight_unit' => (string) Configuration::get('PS_WEIGHT_UNIT'));
        $item['categories'] = $this->categories($productId);
        $item['images'] = $this->images($productId, (string) $row['link_rewrite']);
        $item['features'] = $this->features($productId);
        $item['combinations'] = $this->combinations($productId);
        return array_merge(array('ok' => true, 'bridge' => 'ecconnect', 'read_only' => true, 'product' => $item), $this->context());
    }

    private function categories($id)
    {
        $rows = Product::getProductCategoriesFull((int) $id, $this->langId);
        if (!is_array($rows) || count($rows) > self::MAX_RELATIONS) {
            throw new RuntimeException('product_too_large');
        }
        $out = array();
        foreach ($rows as $row) {
            $out[] = array('id' => (int) $row['id_category'], 'name' => (string) $row['name']);
        }
        usort($out, function ($a, $b) { return $a['id'] <=> $b['id']; });
        return $out;
    }

    private function images($id, $slug)
    {
        $rows = Image::getImages($this->langId, (int) $id, null, $this->shopId);
        if (!is_array($rows) || count($rows) > self::MAX_RELATIONS) {
            throw new RuntimeException('product_too_large');
        }
        $out = array();
        foreach ($rows as $row) {
            $imageId = (int) $row['id_image'];
            $out[] = array('id' => $imageId, 'position' => (int) $row['position'], 'cover' => (int) $row['cover'] === 1,
                'legend' => (string) $row['legend'], 'url' => (string) Context::getContext()->link->getImageLink($slug, $id . '-' . $imageId));
        }
        return $out;
    }

    private function features($id)
    {
        $rows = Product::getFrontFeaturesStatic($this->langId, (int) $id);
        if (!is_array($rows) || count($rows) > self::MAX_RELATIONS) {
            throw new RuntimeException('product_too_large');
        }
        $out = array();
        foreach ($rows as $row) {
            $out[] = array('id' => (int) $row['id_feature'], 'value_id' => (int) $row['id_feature_value'], 'name' => (string) $row['name'], 'value' => (string) $row['value']);
        }
        return $out;
    }

    private function combinations($id)
    {
        $product = new Product((int) $id, false, $this->langId, $this->shopId);
        $rows = $product->getAttributeCombinations($this->langId);
        if (!is_array($rows) || count($rows) > 5000) {
            throw new RuntimeException('product_too_large');
        }
        $byId = array();
        foreach ($rows as $row) {
            $key = (int) $row['id_product_attribute'];
            if (!isset($byId[$key])) {
                if (count($byId) >= self::MAX_RELATIONS) {
                    throw new RuntimeException('product_too_large');
                }
                $byId[$key] = array('id' => $key, 'reference' => (string) $row['reference'],
                    'ean13' => (string) $row['ean13'], 'price_impact_tax_excl' => (string) $row['price'],
                    'weight_impact' => (string) $row['weight'], 'default' => (int) $row['default_on'] === 1,
                    'minimal_quantity' => (int) $row['minimal_quantity'],
                    'quantity' => $this->quantity($id, $key), 'attributes' => array());
            }
            $byId[$key]['attributes'][] = array('id' => (int) $row['id_attribute'],
                'group_id' => (int) $row['id_attribute_group'], 'name' => (string) $row['attribute_name'],
                'group_name' => (string) $row['group_name']);
        }
        ksort($byId, SORT_NUMERIC);
        return array_values($byId);
    }
    public function exportProduct($id)
    {
        $result=$this->product($id);
        if($result===null)return null;
        $localized = new Product((int) $id, false, null, $this->shopId);
        $names = is_array($localized->name) ? $localized->name : array();
        if (count($names) > 100) { throw new RuntimeException('product_too_large'); }
        ksort($names, SORT_NUMERIC);
        $out = array();
        foreach ($names as $languageId => $name) {
            $out[] = array('language_id' => (int) $languageId, 'name' => (string) $name,
                'description_html' => (string) ($localized->description[$languageId] ?? ''),
                'short_description_html' => (string) ($localized->description_short[$languageId] ?? ''),
                'seo' => array('title' => (string) ($localized->meta_title[$languageId] ?? ''),
                    'description' => (string) ($localized->meta_description[$languageId] ?? ''),
                    'slug' => (string) ($localized->link_rewrite[$languageId] ?? '')));
        }
        $result['product']['translations']=$out;
        $combinationIds = array_fill_keys(array_column($result['product']['combinations'], 'id'), true);
        $supplierRows = ProductSupplier::getSupplierCollection((int) $id, false);
        $out = array(); $namesById = array();
        foreach ($supplierRows as $row) {
            $attributeId = (int) $row->id_product_attribute;
            if ($attributeId !== 0 && !isset($combinationIds[$attributeId])) { continue; }
            if (count($out) >= self::MAX_RELATIONS) { throw new RuntimeException('product_too_large'); }
            $supplierId = (int) $row->id_supplier;
            if (!isset($namesById[$supplierId])) {
                $supplier = new Supplier($supplierId);
                $namesById[$supplierId] = Validate::isLoadedObject($supplier) ? (string) $supplier->name : '';
            }
            $out[] = array('supplier_id' => $supplierId, 'name' => $namesById[$supplierId],
                'combination_id' => $attributeId, 'reference' => (string) $row->product_supplier_reference,
                'supplier_price_tax_excl' => (string) $row->product_supplier_price_te,
                'currency_id' => (int) $row->id_currency);
        }
        $result['product']['supplier_links'] = $out;
        // Deliberately no customer/cart-specific or shop-group-specific pricing data.
        $prices = SpecificPrice::getByProductId((int) $id);
        if (!is_array($prices)) { throw new RuntimeException('catalog_unavailable'); }
        $out = array();
        foreach ($prices as $row) {
            $attributeId = (int) $row['id_product_attribute'];
            if (!in_array((int) $row['id_shop'], array(0, $this->shopId), true) ||
                (int) $row['id_shop_group'] !== 0 || (int) $row['id_customer'] !== 0 ||
                (int) $row['id_cart'] !== 0 || $attributeId !== 0 && !isset($combinationIds[$attributeId])) { continue; }
            if (count($out) >= self::MAX_RELATIONS) { throw new RuntimeException('product_too_large'); }
            $out[] = array('id' => (int) $row['id_specific_price'], 'combination_id' => $attributeId,
                'shop_id' => (int) $row['id_shop'], 'currency_id' => (int) $row['id_currency'],
                'country_id' => (int) $row['id_country'], 'group_id' => (int) $row['id_group'],
                'price_tax_excl' => (string) $row['price'], 'from_quantity' => (int) $row['from_quantity'],
                'reduction' => (string) $row['reduction'], 'reduction_tax' => (bool) (int) $row['reduction_tax'],
                'reduction_type' => (string) $row['reduction_type'], 'from' => (string) $row['from'],
                'to' => (string) $row['to']);
        }
        usort($out, function ($a, $b) { return $a['id'] <=> $b['id']; });
        $result['product']['specific_prices'] = $out;
        $result['product']['price_scope']='base_and_non_customer_non_cart_non_shopgroup_specific_prices';
        return $result;
    }

}

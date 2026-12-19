---
title: Loading attribute values
weight: 36
---

## Reading fields of a collection

With Laravel's relationship autoloading, a field reads its values for every model loaded together, one query per attribute:

```php
$products = Product::query()->get()->withRelationshipAutoloading();

foreach ($products as $product) {
    $product->name;  // one query for the whole collection
    $product->color; // and one more
}
```

Only the attributes you read are loaded, with the values variants inherit from their parents. Enable autoloading for every query with `Model::automaticallyEagerLoadRelationships()`. Without it, each model reads its own values.

Each model gets an attribute this way once. After a write through the package, a field that was not read yet asks the database for the current value. Changes made with raw SQL are seen after `refresh()`, as with any loaded relation.

Use the `attribute_values` relation when you need every stored value rather than a few fields.

## Loading stored values

```php
$product->load('attribute_values');
$product->attribute_values; // Collection<EntityAttribute>
```

## Reading resolved values

Use `values()` to retrieve rows with resolved field values:

```php
$product->eav()->values();                    // Collection — all attributes
$product->eav()->values(['color', 'weight']); // Collection — specific codes only
$product->eav()->values(paginated: 15);       // LengthAwarePaginator

// Apply request filters.
$product->eav()->values(query: fn (Builder $query) => $query->filter($request->input('filter', [])));
```

Pagination and custom constraints query the database.

Eager load related data before rendering a collection:

```php
$products->load([
    'attribute_values' => fn ($q) => $q->with([
        'attribute.type',
        'attribute.group.translations',
        'attribute.translations',
        'attribute.enums.translations',
        'translations',
    ]),
]);

foreach ($products as $product) {
    $values = $product->eav()->values(); // no DB queries
}
```

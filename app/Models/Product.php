<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Product extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'description',
        'price_usd',
        'price_bs',
        'category_id',    // ✅ Relación con categorías
        'category',       // ✅ Campo de texto para el nombre de categoría
        'tag',
        'badge',
        'image_url',      // ✅ URL de la imagen
        'is_active',
    ];

    protected $appends = [
        'price',
    ];

    protected $casts = [
        'price_usd' => 'float',
        'price_bs' => 'float',
        'is_active' => 'boolean',
    ];

    /**
     * ✅ MUTATOR AUTOMÁTICO: Rellena 'category' cuando se crea o actualiza
     * Sincroniza automáticamente el campo 'category' (texto) con el nombre 
     * de la categoría relacionada via category_id
     */
    protected static function booted()
    {
        static::saving(function ($product) {
            // Si hay category_id, obtener el nombre de la categoría y rellenarlo
            if ($product->category_id) {
                $cat = Category::find($product->category_id);
                if ($cat) {
                    $product->category = $cat->name;
                } else {
                    $product->category = 'General';
                }
            } else {
                // Si no hay category_id, usar 'General' como default
                $product->category = 'General';
            }
        });
    }

    /**
     * Accessor para el precio (alias de price_usd)
     * Permite usar $product->price además de $product->price_usd
     */
    public function getPriceAttribute()
    {
        return $this->price_usd;
    }

    /**
     * ✅ Relación con Categoría
     * Un producto pertenece a una categoría
     */
    public function category()
    {
        return $this->belongsTo(Category::class, 'category_id');
    }

    /**
     * Relación con órdenes (muchos a muchos)
     * Un producto puede estar en muchas órdenes
     */
    public function orders()
    {
        return $this->belongsToMany(Order::class, 'order_items')
            ->withPivot('quantity', 'note', 'subtotal')
            ->withTimestamps();
    }
}
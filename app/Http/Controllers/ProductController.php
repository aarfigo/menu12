<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\Category;
use App\Models\DeliveryZone;
use App\Models\Settings; 
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ProductController extends Controller
{
    public function menu()
    {
        $products = Product::where('is_active', true)
            ->with('category') 
            ->get();

        $categories = Category::where('is_active', true)
            ->orderBy('order')
            ->get();

        $zones = DeliveryZone::where('is_active', true)->get();
        $exchangeRate = Settings::get('exchange_rate', 40.00);

        return view('menu', compact('products', 'categories', 'zones', 'exchangeRate'));
    }

    public function index()
    {
        if (request()->wantsJson()) {
            return response()->json([
                'success' => true,
                'data' => Product::where('is_active', true)
                    ->with('category')
                    ->get(),
                'message' => 'Productos obtenidos exitosamente'
            ]);
        }

        $products = Product::with('category')->get();
        $categories = Category::orderBy('order')->get();
        $exchangeRate = Settings::get('exchange_rate', 40.00);

        return view('admin.index', compact('products', 'categories', 'exchangeRate'));
    }

    public function show($id)
    {
        $product = Product::with('category')->find($id);

        if (!$product) {
            return response()->json([
                'success' => false,
                'message' => 'Producto no encontrado'
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $product
        ]);
    }

    /**
     * Procesa la subida de imagen y retorna la URL
     */
    private function processImage($imageFile)
    {
        try {
            // Generar nombre único para la imagen
            $filename = Str::uuid() . '.' . $imageFile->getClientOriginalExtension();
            
            // Guardar en storage/app/public/products
            $path = $imageFile->storeAs('products', $filename, 'public');
            
            if (!$path) {
                throw new \Exception('No se pudo guardar la imagen en el almacenamiento');
            }
            
            // Retornar URL completa
            $url = Storage::disk('public')->url($path);
            
            // Validar que la URL sea válida
            if (!$url) {
                throw new \Exception('No se pudo generar la URL de la imagen');
            }
            
            return $url;
        } catch (\Exception $e) {
            \Log::error('Error al procesar imagen: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Elimina una imagen del almacenamiento
     */
    private function deleteImage($imageUrl)
    {
        try {
            if (!$imageUrl) {
                return true;
            }
            
            // Extraer la ruta del URL
            $path = str_replace('/storage/', '', $imageUrl);
            $path = str_replace(config('app.url') . '/storage/', '', $path);
            
            // Intentar eliminar del disco público
            if (Storage::disk('public')->exists($path)) {
                Storage::disk('public')->delete($path);
                \Log::info('Imagen eliminada: ' . $path);
            }
            
            return true;
        } catch (\Exception $e) {
            \Log::warning('Error al eliminar imagen: ' . $e->getMessage());
            // No lanzar excepción, continuar
            return true;
        }
    }

    protected function normalizeProductData(Request $request, $product = null): array
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'price_usd' => 'required|numeric|min:0',
            'price' => 'nullable|numeric|min:0',
            'price_bs' => 'nullable|numeric|min:0',
            'category_id' => 'required|integer|exists:categories,id',
            'tag' => 'nullable|string|max:100',
            'badge' => 'nullable|string|max:100',
            'image' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
            'remove_image' => 'nullable|boolean',
        ]);

        // ✅ Manejar is_active correctamente
        if ($request->has('is_active')) {
            $validated['is_active'] = true;
        } elseif ($product) {
            $validated['is_active'] = $product->is_active; 
        } else {
            $validated['is_active'] = true;
        }

        // ✅ MEJORADO: Lógica completa de imágenes con manejo de errores

        // Caso 1: Solicitud de eliminar imagen
        if ($request->has('remove_image') && $request->remove_image == '1') {
            if ($product && $product->image_url) {
                $this->deleteImage($product->image_url);
            }
            $validated['image_url'] = null;
            \Log::info('Producto ' . ($product->id ?? 'nuevo') . ': Imagen marcada para eliminar');
        }
        // Caso 2: Nueva imagen subida (reemplaza anterior)
        elseif ($request->hasFile('image')) {
            \Log::info('Procesando nueva imagen para producto ' . ($product->id ?? 'nuevo'));
            
            try {
                // Eliminar imagen anterior si existe
                if ($product && $product->image_url) {
                    $this->deleteImage($product->image_url);
                }

                // Guardar nueva imagen
                $imageUrl = $this->processImage($request->file('image'));
                $validated['image_url'] = $imageUrl;
                \Log::info('Imagen guardada exitosamente: ' . $imageUrl);
                
            } catch (\Exception $e) {
                \Log::error('Error al procesar imagen: ' . $e->getMessage());
                throw new \Exception('Error al subir la imagen: ' . $e->getMessage());
            }
        }
        // Caso 3: Sin cambios de imagen (mantener la existente)
        else {
            if ($product && $product->image_url) {
                $validated['image_url'] = $product->image_url;
                \Log::info('Manteniendo imagen existente del producto ' . $product->id);
            } else {
                $validated['image_url'] = null;
            }
        }

        // Convertir price a price_usd si se envía
        if ($request->filled('price')) {
            $validated['price_usd'] = $validated['price'];
            unset($validated['price']);
        }

        // Calcular price_bs automáticamente si no se proporciona
        if (!$request->filled('price_bs') || $request->price_bs == 0) {
            $exchangeRate = Settings::get('exchange_rate', 40.00);
            $validated['price_bs'] = $validated['price_usd'] * $exchangeRate;
        }

        // NO incluir 'category' en el array validado
        if (isset($validated['category'])) {
            unset($validated['category']);
        }

        // NO incluir 'remove_image' en el array (no es columna de BD)
        if (isset($validated['remove_image'])) {
            unset($validated['remove_image']);
        }

        return $validated;
    }

    public function store(Request $request)
    {
        try {
            $validated = $this->normalizeProductData($request);
            $product = Product::create($validated);

            if ($request->wantsJson()) {
                $product->load('category');
                return response()->json([
                    'success' => true,
                    'data' => $product,
                    'message' => 'Producto creado exitosamente'
                ], 201);
            }

            return redirect()->back()->with('success', 'Producto creado exitosamente ✓');
        } catch (\Exception $e) {
            \Log::error('Error al crear producto: ' . $e->getMessage());
            
            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
            }
            
            return redirect()->back()->withErrors(['error' => $e->getMessage()]);
        }
    }

    public function update(Request $request, $id)
    {
        try {
            $product = Product::find($id);

            if (!$product) {
                if ($request->wantsJson()) {
                    return response()->json(['success' => false, 'message' => 'Producto no encontrado'], 404);
                }
                return redirect()->back()->withErrors(['Producto no encontrado']);
            }

            $validated = $this->normalizeProductData($request, $product);
            $product->update($validated);

            if ($request->wantsJson()) {
                $product->load('category');
                return response()->json([
                    'success' => true,
                    'data' => $product,
                    'message' => 'Producto actualizado exitosamente'
                ]);
            }

            return redirect()->back()->with('success', 'Producto actualizado exitosamente ✓');
        } catch (\Exception $e) {
            \Log::error('Error al actualizar producto: ' . $e->getMessage());
            
            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
            }
            
            return redirect()->back()->withErrors(['error' => $e->getMessage()]);
        }
    }

    public function destroy(Request $request, $id)
    {
        try {
            $product = Product::find($id);

            if (!$product) {
                if ($request->wantsJson()) {
                    return response()->json(['success' => false, 'message' => 'Producto no encontrado'], 404);
                }
                return redirect()->back()->withErrors(['Producto no encontrado']);
            }

            // Eliminar imagen si existe
            if ($product->image_url) {
                $this->deleteImage($product->image_url);
            }

            $product->delete();

            if ($request->wantsJson()) {
                return response()->json(['success' => true, 'message' => 'Producto eliminado exitosamente']);
            }

            return redirect()->back()->with('success', 'Producto eliminado exitosamente ✓');
        } catch (\Exception $e) {
            \Log::error('Error al eliminar producto: ' . $e->getMessage());
            
            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
            }
            
            return redirect()->back()->withErrors(['error' => $e->getMessage()]);
        }
    }

    public function byCategory($categoryId)
    {
        return response()->json([
            'success' => true,
            'data' => Product::where('category_id', $categoryId)
                ->where('is_active', true)
                ->with('category')
                ->get(),
            'message' => "Productos obtenidos"
        ]);
    }
}

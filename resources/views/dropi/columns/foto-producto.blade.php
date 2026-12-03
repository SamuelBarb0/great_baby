{{-- La foto del producto en «Buscar producto» (3-dic-2026): la del ERP o, si no hay,
     la de Dropi (FotosDropi). Al pasar el mouse se ve grande. --}}
@php
    $producto = $getRecord();
    $url = $producto->imagenes->first()?->url()
        ?? app(\App\Modules\Dropi\Services\FotosDropi::class)->urlDeProducto($producto->id);
@endphp
@if ($url)
    {{-- La grande va fija en la pantalla: la tabla recorta lo que se sale de ella. --}}
    <div x-data="{ grande: false, x: 0, y: 0 }"
         @mouseenter="const r = $el.getBoundingClientRect(); x = r.right + 8; y = Math.max(8, Math.min(r.top - 96, window.innerHeight - 248)); grande = true"
         @mouseleave="grande = false" style="width:48px;height:48px;">
        <img src="{{ $url }}" alt="" loading="lazy" onerror="this.parentElement.remove()"
             style="width:48px;height:48px;object-fit:contain;border-radius:.4rem;background:#fff;border:1px solid rgba(148,163,184,.3);">
        <img x-show="grande" x-cloak src="{{ $url }}" alt="" :style="{ left: x + 'px', top: y + 'px' }"
             style="position:fixed;width:240px;height:240px;object-fit:contain;background:#fff;border-radius:.6rem;box-shadow:0 10px 30px rgba(0,0,0,.35);z-index:50;pointer-events:none;">
    </div>
@else
    <div style="width:48px;height:48px;border-radius:.4rem;border:1px dashed rgba(148,163,184,.35);"></div>
@endif

<?php

namespace App\Http\Controllers\App;

use App\Auth\Permisos;
use App\Http\Controllers\Controller;
use App\Modules\Marketing\Models\InformeCampana;
use App\Modules\Marketing\Models\InformeMarketing;
use App\Modules\Marketing\Models\InformePublicacion;
use App\Modules\Marketing\Models\MarketingPost;
use App\Modules\Marketing\Services\InformeMensual;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Informe mensual de Marketing (3-dic-2026, «Requerimientos Marketing V5», 6):
 * se cargan los datos del mes por pestañas, el sistema propone los textos y
 * Marketing los corrige antes de sacar el PDF de 16 secciones.
 */
class MarketingInformesController extends Controller implements HasMiddleware
{
    /** Las imágenes van dentro del PDF: sólo formatos que dompdf dibuja. */
    private const IMAGEN = ['nullable', 'image', 'mimes:jpg,jpeg,png', 'max:8192'];

    public function __construct(private InformeMensual $informe) {}

    public static function middleware(): array
    {
        return [
            new Middleware(function (Request $r, \Closure $next) {
                abort_unless(Permisos::puede($r->user(), 'marketing_informe'), 403);

                return $next($r);
            }),
        ];
    }

    public function index(): Response
    {
        $informes = InformeMarketing::withCount(['publicaciones', 'campanas'])->orderByDesc('periodo')->get();

        return Inertia::render('Marketing/Informes/Index', [
            'informes' => $informes->map(fn (InformeMarketing $i) => [
                'id' => $i->id,
                'periodo' => $i->periodo,
                'periodo_label' => $i->periodoLabel(),
                'publicaciones' => $i->publicaciones_count,
                'campanas' => $i->campanas_count,
                'generado_en' => $i->generado_en?->format('Y-m-d H:i'),
                'actualizado' => $i->updated_at?->format('Y-m-d H:i'),
            ]),
            // Por defecto, el mes que acaba de cerrar.
            'sugerido' => now('America/Bogota')->subMonthNoOverflow()->format('Y-m'),
        ]);
    }

    public function crear(Request $r): RedirectResponse
    {
        $d = $r->validate(['periodo' => ['required', 'date_format:Y-m']], ['periodo.required' => 'Elija el mes.']);
        $i = InformeMarketing::firstOrCreate(['periodo' => $d['periodo']], ['creado_por' => $r->user()->id]);
        if ($i->wasRecentlyCreated) {
            $this->informe->traerDelErp($i);
        }

        return redirect("/app/marketing/informes/{$i->id}");
    }

    public function show(Request $r, InformeMarketing $informe): Response
    {
        $informe->load(['publicaciones', 'campanas']);
        $calculo = $this->informe->calcular($informe);

        return Inertia::render('Marketing/Informes/Editor', [
            'pestana' => in_array($r->query('pestana'), ['redes', 'pautas', 'resultados', 'textos'], true) ? $r->query('pestana') : 'redes',
            'informe' => [
                'id' => $informe->id,
                'periodo' => $informe->periodo,
                'periodo_label' => $informe->periodoLabel(),
                'metricas' => $informe->metricas ?? (object) [],
                'resultados' => $informe->resultados ?? (object) [],
                'generado_en' => $informe->generado_en?->format('Y-m-d H:i'),
            ],
            'publicaciones' => $informe->publicaciones->map(fn (InformePublicacion $p) => [
                'id' => $p->id, 'fecha' => $p->fecha->toDateString(), 'tipo' => $p->tipo, 'descripcion' => $p->descripcion,
                'destacada' => $p->destacada, 'imagen' => $p->imagen ? "/app/marketing/informes/imagen/publicacion/{$p->id}" : null,
                'de_parrilla' => (bool) $p->post_id,
            ]),
            'campanas' => $informe->campanas->map(fn (InformeCampana $c) => [
                ...$c->only(['id', 'nombre', 'unidad', 'tipo_resultado', 'resultado_otro', 'resultados', 'costo_resultado', 'inversion', 'impresiones', 'alcance', 'ctr', 'ctr_tipo', 'creativo_enlace', 'destacada']),
                'creativo' => $c->creativo ? "/app/marketing/informes/imagen/campana/{$c->id}" : null,
            ]),
            'calculo' => $calculo,
            'textos' => $this->informe->textos($informe, $calculo),
            'catalogos' => [
                'plataformas' => InformeMarketing::PLATAFORMAS,
                'metricas' => InformeMarketing::METRICAS,
                'tipos_publicacion' => InformePublicacion::TIPOS,
                'unidades' => InformeCampana::UNIDADES,
                'tipos_resultado' => InformeCampana::TIPOS_RESULTADO,
            ],
        ]);
    }

    public function metricas(Request $r, InformeMarketing $informe): RedirectResponse
    {
        $reglas = ['metricas.interacciones_total' => ['nullable', 'integer', 'min:0']];
        foreach (InformeMarketing::PLATAFORMAS as $p => $_) {
            foreach (InformeMarketing::METRICAS as $m => $__) {
                $reglas["metricas.{$p}.{$m}"] = $m === 'seguidores_variacion' ? ['nullable', 'integer'] : ['nullable', 'integer', 'min:0'];
            }
        }
        $d = $r->validate($reglas);
        $informe->update(['metricas' => $d['metricas'] ?? [], 'actualizado_por' => $r->user()->id]);

        return back()->with('success', 'Métricas guardadas.');
    }

    public function resultados(Request $r, InformeMarketing $informe): RedirectResponse
    {
        $d = $r->validate([
            'mayoristas.ventas' => ['nullable', 'numeric', 'min:0'],
            'mayoristas.ventas_descuentos' => ['nullable', 'numeric', 'min:0'],
            'mayoristas.observaciones' => ['nullable', 'string', 'max:3000'],
            'dropi.ventas' => ['nullable', 'numeric', 'min:0'],
            'dropi.devoluciones' => ['nullable', 'numeric', 'min:0'],
            'dropi.pedidos' => ['nullable', 'integer', 'min:0'],
            'dropi.destacados' => ['nullable', 'string', 'max:1000'],
            'dropi.observaciones' => ['nullable', 'string', 'max:3000'],
        ]);
        // La foto del ERP no se toca desde aquí.
        $informe->update([
            'resultados' => ['erp' => $informe->resultados['erp'] ?? null, 'mayoristas' => $d['mayoristas'] ?? [], 'dropi' => $d['dropi'] ?? []],
            'actualizado_por' => $r->user()->id,
        ]);

        return back()->with('success', 'Resultados guardados.');
    }

    public function erp(InformeMarketing $informe): RedirectResponse
    {
        $this->informe->traerDelErp($informe);

        return back()->with('success', 'Cifras actualizadas desde el ERP.');
    }

    public function textos(Request $r, InformeMarketing $informe): RedirectResponse
    {
        $d = $r->validate([
            'textos' => ['array'],
            'textos.*' => ['nullable', 'string', 'max:5000'],
            'restablecer' => ['nullable', Rule::in(array_keys(InformeMensual::SECCIONES_TEXTO))],
        ]);
        $textos = $informe->textos ?? [];
        if (! empty($d['restablecer'])) {
            // Vuelve al texto que propone el sistema con las cifras de hoy.
            unset($textos[$d['restablecer']]);
        } else {
            $propuestos = $this->informe->propuestos($informe, $this->informe->calcular($informe));
            foreach (array_intersect_key($d['textos'] ?? [], InformeMensual::SECCIONES_TEXTO) as $k => $v) {
                // Si quedó igual a lo propuesto no se guarda: así sigue las cifras.
                if (trim((string) $v) === '' || $v === $propuestos[$k]) {
                    unset($textos[$k]);
                } else {
                    $textos[$k] = $v;
                }
            }
        }
        $informe->update(['textos' => $textos ?: null, 'actualizado_por' => $r->user()->id]);

        return back()->with('success', empty($d['restablecer']) ? 'Textos guardados.' : 'Texto restablecido.');
    }

    // ─── publicaciones ───

    public function publicacionCrear(Request $r, InformeMarketing $informe): RedirectResponse
    {
        $d = $this->validarPublicacion($r, $informe);
        $p = $informe->publicaciones()->create(collect($d)->except('imagen')->all());
        $this->guardarImagen($p, 'imagen', $r->file('imagen'));

        return back()->with('success', 'Publicación agregada.');
    }

    public function publicacionActualizar(Request $r, InformePublicacion $publicacion): RedirectResponse
    {
        $d = $this->validarPublicacion($r, $publicacion->informe);
        $publicacion->update(collect($d)->except('imagen')->all());
        $this->guardarImagen($publicacion, 'imagen', $r->file('imagen'));

        return back()->with('success', 'Publicación actualizada.');
    }

    public function publicacionBorrar(InformePublicacion $publicacion): RedirectResponse
    {
        $this->borrarArchivo($publicacion->imagen);
        $publicacion->delete();

        return back()->with('success', 'Publicación quitada.');
    }

    /** Lo publicado en la Parrilla de contenido ese mes, sin repetir lo ya traído. */
    public function desdeParrilla(InformeMarketing $informe): RedirectResponse
    {
        $ya = $informe->publicaciones()->whereNotNull('post_id')->pluck('post_id')->all();
        $posts = MarketingPost::query()->where('estado', 'publicado')
            ->whereBetween('fecha_publicacion', [$informe->inicio()->toDateString(), $informe->inicio()->endOfMonth()->toDateString()])
            ->whereNotIn('id', $ya)->get();
        foreach ($posts as $post) {
            $informe->publicaciones()->create([
                'fecha' => $post->fecha_publicacion,
                'tipo' => match ($post->tipo) { 'reel' => 'reel', default => 'publicacion' },
                'descripcion' => Str::limit(trim(($post->titulo ?? '').' · '.($post->canal ?? ''), ' ·'), 490, ''),
                'post_id' => $post->id,
            ]);
        }

        return back()->with('success', $posts->isEmpty() ? 'La parrilla no tiene publicaciones nuevas de ese mes.' : "Se trajeron {$posts->count()} publicaciones de la parrilla.");
    }

    // ─── campañas ───

    public function campanaCrear(Request $r, InformeMarketing $informe): RedirectResponse
    {
        $d = $this->validarCampana($r);
        $c = $informe->campanas()->create(collect($d)->except('creativo')->all());
        $this->unaDestacada($c);
        $this->guardarImagen($c, 'creativo', $r->file('creativo'));

        return back()->with('success', 'Campaña agregada.');
    }

    public function campanaActualizar(Request $r, InformeCampana $campana): RedirectResponse
    {
        $d = $this->validarCampana($r);
        $campana->update(collect($d)->except('creativo')->all());
        $this->unaDestacada($campana);
        $this->guardarImagen($campana, 'creativo', $r->file('creativo'));

        return back()->with('success', 'Campaña actualizada.');
    }

    public function campanaBorrar(InformeCampana $campana): RedirectResponse
    {
        $this->borrarArchivo($campana->creativo);
        $campana->delete();

        return back()->with('success', 'Campaña quitada.');
    }

    // ─── archivos y PDF ───

    public function imagen(string $tipo, int $id): StreamedResponse
    {
        $ruta = match ($tipo) {
            'publicacion' => InformePublicacion::findOrFail($id)->imagen,
            'campana' => InformeCampana::findOrFail($id)->creativo,
            default => abort(404),
        };
        abort_unless($ruta && Storage::disk(InformeMarketing::DISCO)->exists($ruta), 404);

        return Storage::disk(InformeMarketing::DISCO)->response($ruta);
    }

    public function pdf(Request $r, InformeMarketing $informe): HttpResponse
    {
        $informe->load(['publicaciones', 'campanas']);
        $calculo = $this->informe->calcular($informe);
        $informe->update(['generado_en' => now()]);

        $pdf = Pdf::loadView('marketing.pdf.informe-mensual', [
            'informe' => $informe,
            'c' => $calculo,
            'textos' => $this->informe->textos($informe, $calculo),
            'img' => fn (?string $ruta) => $this->dataUri($ruta),
            'fmt' => $this->informe,
        ])->setPaper('a4', 'landscape');

        $nombre = "informe-marketing-{$informe->periodo}.pdf";

        return $r->boolean('ver') ? $pdf->stream($nombre) : $pdf->download($nombre);
    }

    // ─── internos ───

    private function validarPublicacion(Request $r, InformeMarketing $i): array
    {
        return $r->validate([
            'fecha' => ['required', 'date', 'after_or_equal:'.$i->inicio()->toDateString(), 'before_or_equal:'.$i->inicio()->endOfMonth()->toDateString()],
            'tipo' => ['required', Rule::in(array_keys(InformePublicacion::TIPOS))],
            'descripcion' => ['nullable', 'string', 'max:500'],
            'destacada' => ['boolean'],
            'imagen' => self::IMAGEN,
        ], [
            'fecha.after_or_equal' => 'La fecha debe ser del mes del informe.',
            'fecha.before_or_equal' => 'La fecha debe ser del mes del informe.',
            'imagen.mimes' => 'La imagen debe ser JPG o PNG.',
        ]);
    }

    private function validarCampana(Request $r): array
    {
        return $r->validate([
            'nombre' => ['required', 'string', 'max:200'],
            'unidad' => ['required', Rule::in(array_keys(InformeCampana::UNIDADES))],
            'tipo_resultado' => ['required', Rule::in(array_keys(InformeCampana::TIPOS_RESULTADO))],
            'resultado_otro' => ['nullable', 'required_if:tipo_resultado,otro', 'string', 'max:60'],
            'resultados' => ['nullable', 'integer', 'min:0'],
            'costo_resultado' => ['nullable', 'numeric', 'min:0'],
            'inversion' => ['nullable', 'numeric', 'min:0'],
            'impresiones' => ['nullable', 'integer', 'min:0'],
            'alcance' => ['nullable', 'integer', 'min:0'],
            'ctr' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'ctr_tipo' => ['required', Rule::in(['ctr', 'ctr_unico'])],
            'creativo_enlace' => ['nullable', 'url', 'max:1000'],
            'destacada' => ['boolean'],
            'creativo' => self::IMAGEN,
        ], [
            'nombre.required' => 'Escriba el nombre de la campaña como aparece en Meta Ads.',
            'resultado_otro.required_if' => 'Diga qué resultado mide la campaña.',
            'creativo.mimes' => 'El creativo debe ser JPG o PNG; si es un video, pegue el enlace.',
        ]);
    }

    /** Una sola campaña destacada por unidad: la que va en su página. */
    private function unaDestacada(InformeCampana $c): void
    {
        if ($c->destacada) {
            InformeCampana::where('informe_id', $c->informe_id)->where('unidad', $c->unidad)->whereKeyNot($c->id)->update(['destacada' => false]);
        }
    }

    private function guardarImagen($modelo, string $campo, ?UploadedFile $archivo): void
    {
        if (! $archivo) {
            return;
        }
        $this->borrarArchivo($modelo->{$campo});
        $ruta = $archivo->storeAs('marketing/informes/'.$modelo->informe_id, Str::uuid().'.'.strtolower($archivo->getClientOriginalExtension()), InformeMarketing::DISCO);
        $modelo->update([$campo => $ruta]);
    }

    private function borrarArchivo(?string $ruta): void
    {
        if ($ruta) {
            Storage::disk(InformeMarketing::DISCO)->delete($ruta);
        }
    }

    /** dompdf no lee el disco privado: la imagen va embebida. */
    private function dataUri(?string $ruta): ?string
    {
        if (! $ruta || ! Storage::disk(InformeMarketing::DISCO)->exists($ruta)) {
            return null;
        }
        $mime = Storage::disk(InformeMarketing::DISCO)->mimeType($ruta) ?: 'image/jpeg';

        return "data:{$mime};base64,".base64_encode(Storage::disk(InformeMarketing::DISCO)->get($ruta));
    }
}

<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Auditoria;
use App\Models\PlataformaAjuste;
use App\Support\ChatPortada;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Ajustes de la portada pública (la landing) que el superadmin cambia sin tocar el código. */
class PortadaController extends Controller
{
    public function index(): Response
    {
        $chat = ChatPortada::guardado();

        return Inertia::render('Admin/Portada', [
            'chat' => $chat ? [
                'proveedor' => ChatPortada::PROVEEDORES[$chat['proveedor']]['nombre'],
                'widget' => $chat['widget'],
                'color' => $chat['color'],
                'activo' => $chat['activo'],
            ] : null,
            'colorPorDefecto' => ChatPortada::COLOR,
            'portada' => route('landing'),
        ]);
    }

    /** Guarda el widget de chat: se pega el código completo que da el proveedor o solo la clave. */
    public function guardarChat(Request $request): RedirectResponse
    {
        $datos = $request->validate([
            'codigo' => ['required', 'string', 'max:2000'],
            'color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'activo' => ['required', 'boolean'],
        ], [
            'codigo.required' => 'Pega el código del widget o su clave.',
            'codigo.max' => 'El código es demasiado largo.',
            'color.regex' => 'El color debe tener la forma #244beb.',
        ]);

        $reconocido = ChatPortada::reconocer($datos['codigo']);

        if (! $reconocido) {
            return back()->withErrors(['codigo' => 'No se reconoce el código. Pega el código completo que te da Vendeizi o solo la clave que empieza con "wk_".']);
        }

        $antes = ChatPortada::guardado();
        // el color elegido manda; si no se eligió, vale el que trae el código pegado
        $color = strtolower($datos['color'] ?? ChatPortada::colorEnCodigo($datos['codigo']) ?? ChatPortada::COLOR);
        $activo = (bool) $datos['activo'];

        PlataformaAjuste::guardar(ChatPortada::AJUSTE, [...$reconocido, 'color' => $color, 'activo' => $activo]);

        Auditoria::registrar($request->user(), 'plataforma.portada_chat_guardado', 'plataforma_ajuste', null, [
            'proveedor' => $reconocido['proveedor'],
            'widget_final' => substr($reconocido['widget'], -4),
            'color' => $color,
            'activo' => $activo,
            'antes_activo' => $antes['activo'] ?? null,
        ]);

        return back()->with('success', $activo
            ? 'Chat guardado: ya se muestra en la portada.'
            : 'Chat guardado, pero apagado: no se muestra en la portada.');
    }

    public function quitarChat(Request $request): RedirectResponse
    {
        if (ChatPortada::guardado()) {
            PlataformaAjuste::borrar(ChatPortada::AJUSTE);
            Auditoria::registrar($request->user(), 'plataforma.portada_chat_quitado', 'plataforma_ajuste', null, []);
        }

        return back()->with('success', 'Chat quitado de la portada.');
    }
}

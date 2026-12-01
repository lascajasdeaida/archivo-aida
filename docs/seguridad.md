# Revisión de seguridad (27/11/2026)

Informe de Omar (26/11/2026) sobre la rama `backoffice`. Todos los puntos se corrigieron en la rama `seguridad`.
Controles que el informe ya encontró bien resueltos: SQL parametrizado, escape XSS, CSRF, acceso a disco solo por id,
inyección de fórmulas en CSV, Host Header en recuperación, límites de las planillas .xlsx.

| Punto | Qué pasaba | Corrección |
|---|---|---|
| **A1** | `archivo.php` y el botón «Editar» del sitio usaban los permisos guardados en la sesión sin revalidar | `App::sesionInterna()`: abre la sesión solo si llega la cookie, la revalida contra la base y, si no es válida, no deja sesión ni `Set-Cookie` |
| **A2** | Cambiar correo o perfil dejaba vigentes los enlaces de alta / restablecer | `Usuarios::actualizar()` anula enlaces y cierra sesiones si cambia correo, perfil o estado |
| **A3** | «Deshacer» solo miraba propio / de otros | `Rutas::motivoSinDeshacer()` valida entidad, acción y campos en el servidor (docs/backoffice.md §5) |
| **A4** | La revocación comparaba el reloj de PHP con un `DATETIME` de la base | `usuario.sesion_version` (migración 010), comparado por igualdad exacta |
| **M1** | Carga de datos podía desbloquear «acceso» (y cualquier nombre de campo) | Solo campos que estén bloqueados; «acceso» exige permiso de acceso |
| **M2** | Carga de datos podía publicar o despublicar fichas sueltas; sus altas nacían publicadas | Exige permiso de publicar; las altas de carga de datos nacen sin publicar (decisión del PM) |
| **M3** | Un error de base al revalidar dejaba seguir con los permisos viejos | Falla cerrado: la sesión se cierra |
| **M4** | Sin límite de intentos de ingreso | Tabla `intento`: bloqueo progresivo por correo y por IP (docs/backoffice.md §17) |
| **M5** | Explorar repetía la búsqueda hasta 10 veces (lista acumulada) y una vez por chip sin resultados | Lista acumulada en una sola búsqueda (`Buscador::buscar(..., $antes)`); sugerencias para 6 chips como mucho |
| **M6** | El secreto HMAC podía quedar vacío o leerse a medio escribir | Archivo temporal + `link()` atómico, mínimo 32 caracteres; si falla, error (nunca firma con clave vacía) |
| Privacidad 1 | Un texto desconocido en PRIVADO se importaba como público | Queda `a_revisar` (docs/decisiones.md, Acceso) |
| Privacidad 2 | La confirmación PRIVADO → público solo miraba `VERDADERO` | `Texto::marcaPrivada()` en la ficha, la corrección masiva y deshacer |
| Privacidad 3 | Una ficha nunca publicada respondía 410 y revelaba que el código existe | 404; 410 solo si estuvo publicada y se retiró (con registro en el historial) |
| Endurecimiento 4 | Límite de la Muestra en archivo, no atómico y con falla abierta | Tabla `intento` (5 por hora por IP) |
| Endurecimiento 5 | `SitioPublico::equipo()` sin revalidar y creando sesiones con cookies inventadas | Usa `App::sesionInterna()` (A1) |
| Endurecimiento 6 | «Olvidé mi contraseña» sin límite por IP | 5 por hora por IP |
| Endurecimiento 7 | `bin/crear-usuario.php` no anulaba enlaces ni cerraba sesiones | Usa `Aida\Usuarios` (normaliza el correo, valida la clave, anula y cierra) |

### Segunda revisión (30/11/2026)

| Caso | Problema | Corrección | Prueba |
|---|---|---|---|
| R1 | Un `1` numérico en PRIVADO (la celda llega como número) terminaba público | Números y texto siguen la misma regla: `1` → restringido, `0` → público, otro → `a_revisar`; también en `Texto::marcaPrivada` y la corrección masiva | `prueba_privado_numerico_*` |
| R2 | Un cambio de correo podía cruzarse con la emisión de un enlace al destinatario anterior | Cada enlace guarda el correo al que se mandó (`usuario_token.email`, migración 011) y solo vale si el usuario sigue teniendo ese correo; `crearEnlace()` bloquea la fila del usuario y no emite si el correo ya cambió | `prueba_enlace_*` |
| R3 | Los límites por IP (y de ingreso) se podían superar con pedidos simultáneos: se contaba y después se anotaba | Se anota primero y después se cuenta, incluido el propio pedido; si excede, se borra lo anotado. El ingreso reserva el intento antes de probar la contraseña (`Intentos::reservarLogin`) | `prueba_limite_*`, `prueba_ingreso_*` (20 procesos a la vez) |
| R4 | Un borrador dado de baja devolvía 410 aunque nunca se hubiera publicado | 410 solo si el historial muestra que estuvo publicado (alta publicada o un cambio que lo publicó) y que después se retiró | `prueba_borrador_*`, `prueba_publicado_*`, `prueba_importado_*` |

### Tercera revisión (01/12/2026)

| Caso | Problema | Corrección | Prueba |
|---|---|---|---|
| R5 | El cambio de perfil, correo o estado y la revocación de sesiones y enlaces iban en pasos sueltos: un error intermedio podía dejar una sesión abierta con el rol anterior | `Usuarios::actualizar()` y `cambiarClave()` corren todo (cambio, anulación de enlaces, cierre de sesiones e historial) en una sola transacción, con la fila del usuario bloqueada | `prueba_cambio_de_perfil_*`, `prueba_cambio_de_clave_*` (fallas simuladas con disparadores) |
| R6 | Una ficha retirada mientras su caja seguía sin publicar respondía 410 si la caja se publicaba después, aunque nunca fue visible | `Sitio::fueVisible()` reconstruye en orden los cambios del registro y de su caja: 410 solo si hubo un momento en que la ficha y la caja estaban publicadas a la vez | `prueba_retirada_*`, `prueba_despublicada_*` |
| R7 | En las pruebas de concurrencia, una excepción de un proceso hijo contaba como un rechazo por cupo | Cada proceso sale con 0 (pasó), 1 (rechazado) o 2 (error); cualquier error o salida anormal hace fallar la prueba | `prueba_concurrencia_un_error_falla_la_prueba` |

Contra el commit anterior (2f32bb4) fallan 6 de las 25 pruebas.

Pruebas de regresión: `pruebas/php/` (sin dependencias; necesitan una base vacía exclusiva de pruebas y la extensión
`pcntl` para las de concurrencia):

    AIDA_PRUEBAS_DB=aida_pruebas AIDA_PRUEBAS_USER=aida AIDA_PRUEBAS_PASS=... php pruebas/php/correr.php

Contra el código anterior a esta revisión fallan 9 de las 16 (en la de IP pasaban 15 de 20 pedidos simultáneos con un
límite de 5).

## Al desplegar

1. `php bin/migrar.php --simular` y después `php bin/migrar.php` (aplica la 010 y la 011).
2. Las sesiones abiertas antes del despliegue se cierran una vez (no tienen versión): hay que volver a ingresar.
3. Los enlaces de acceso pendientes de antes de la 011 (sin correo guardado) dejan de valer: se manda uno nuevo.

## Cómo se probó

Contra la base local con el servidor embebido: cambio de perfil, de correo y de contraseña (en el mismo segundo)
cortan la sesión; `archivo.php` con una sesión dada de baja responde 403 «a pedido»; cookie inventada sin `Set-Cookie`;
el 6.º ingreso fallido queda bloqueado aun con la clave correcta; data_entry recibe 403 al deshacer su alta, al
desbloquear «acceso» y no cambia `publicado`; un admin degradado no puede revertir su cambio de acceso; deshacer que
vuelve público algo con marca en PRIVADO se rechaza; 404 para fichas de cajas sin publicar y a revisar, 410 para una
retirada; la lista acumulada de Explorar da el mismo resultado que antes; 8 procesos simultáneos crean un único secreto;
la simulación de importación del Excel completo no cambia ningún acceso.

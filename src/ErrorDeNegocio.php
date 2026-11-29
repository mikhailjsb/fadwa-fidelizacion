<?php
declare(strict_types=1);

/**
 * Error esperable, provocado por lo que hizo el usuario: RUN inválido,
 * puntos insuficientes, monto en cero.
 *
 * La distinción con las demás excepciones es deliberada: el mensaje de
 * ErrorDeNegocio SIEMPRE se puede mostrar en pantalla. El de cualquier otra
 * excepción NO, porque puede traer consultas SQL, rutas del servidor o
 * datos de conexión.
 */
final class ErrorDeNegocio extends RuntimeException
{
}

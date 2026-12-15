<?php
// Configuración del actualizador. Este archivo NO debe ser accesible desde la web (ver .htaccess).
return [
    // Correo de contacto que NCBI (PubMed) pide y que MyMemory usa para ampliar su cupo gratuito.
    'contacto_email' => '',

    // Solo si usas el cron por URL del panel de IONOS (no hace falta con el cron de consola).
    // Vacío = acceso web desactivado. Si lo usas: cadena larga y aleatoria (letras y números).
    'token_web' => '',

    // Solo para el modo URL: cada cuántos días se recopila. (El cron de consola manda con su calendario.)
    'intervalo_dias' => 15,

    // Días hacia atrás que se consultan en cada recopilación (45 da margen sobre el intervalo).
    'dias_atras' => 45,
    'max_pubmed' => 150,
    'max_ensayos' => 100,

    // --- Traducción al castellano (gratuita) ---
    // Clave de DeepL (la de prueba o la API Free; termina en ":fx"). Vacía = no usa DeepL.
    // Si cambias de clave, el contador de caracteres se reinicia solo.
    'deepl_api_key' => '',

    // Cómo cuenta tu cuenta de DeepL la cuota gratuita:
    //   'total'   = cantidad fija que no se renueva (p. ej. la prueba de 1.000.000 de caracteres).
    //   'mensual' = se renueva cada mes (p. ej. DeepL API Free de 500.000 al mes).
    'cuota_deepl' => 'total',
    // Presupuesto que el script se permite gastar (deja margen bajo el límite real de tu cuenta).
    'limite_chars_deepl' => 900000,

    // Los títulos siempre tienen prioridad (cuestan poco). Los resúmenes (que gastan mucho más)
    // solo se traducen mientras no se haya gastado el (100 - reserva) % del presupuesto.
    'reserva_titulos_pct' => 25,
    // Máximo de caracteres de cada resumen que se traducen (el resto se corta con […]).
    // Ponlo en 0 para traducir SOLO títulos con DeepL y no gastar cuota en resúmenes.
    'max_chars_resumen' => 1000,

    // Respaldo gratuito sin registro (solo títulos) si DeepL no está configurado o se agota.
    'mymemory_respaldo' => true,

    // Solo modo URL (IONOS corta a los 60 s). En consola se ignoran y se traduce todo.
    'max_traducciones_por_llamada' => 20,
    'presupuesto_seg' => 40,
];

# NexBanco

Frontend React y API PHP en un servicio Docker de Render. La base MySQL banco_digital se aloja en Aiven. El botón Keycloak SSO queda deshabilitado hasta que se configure la integración central.

## Primer despliegue

1. Crea un servicio MySQL nuevo en Aiven y una base banco_digital. Importa en ella el esquema SQL inicial entregado por separado. El esquema crea tablas, una vista, un procedimiento y un disparador. Usa una base vacía para esta importación.
2. En Render, crea un Blueprint desde este repositorio. Define DB_HOST, DB_PORT, DB_USER y DB_PASS con los valores del servicio nuevo. Agrega el certificado CA de Aiven como archivo secreto llamado aiven-ca.pem antes de comprobar el arranque. Si el despliegue arrancó antes de cargarlo, vuelve a desplegar.
3. El arranque aplica las migraciones PHP y expone el frontend y la API bajo la misma URL. /health.php devuelve HTTP 204 cuando puede consultar MySQL.
4. Los siguientes despliegues se inician manualmente. El plan Free de Render puede suspender la aplicación cuando queda inactiva.

El Compose original requiere los archivos locales del ZIP, incluidos los recursos de Keycloak e inicialización de MySQL. El despliegue de Render usa Dockerfile.render.

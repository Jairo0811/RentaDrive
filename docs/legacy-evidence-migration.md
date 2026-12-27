# Migración de evidencias públicas antiguas a almacenamiento privado

Las fotos nuevas de inspecciones ya se almacenan de forma privada. Este procedimiento sirve únicamente para registros anteriores cuyos campos \`inspections.photos\` todavía apuntan a archivos del disco \`public\`. No aplica a fotos de catálogo de vehículos.

## Seguridad y alcance

- Por defecto el comando **simula**; no hace cambios.
- Con \`--apply\` copia cada fotografía a \`rentadrive-evidence/{company_id}/{inspection_id}/\` en el disco privado \`local\` o \`s3\`.
- Comprueba existencia, extensión, tamaño (máximo 25 MiB), rutas inseguras y huella SHA-256 de cada copia.
- Actualiza las referencias solo después de copiar y verificar todas las fotos de la inspección. No cambia la base de datos cuando hay errores en ese expediente.
- Procesa empresas explícitamente sin el scope de tenant, pero siempre utiliza su \`company_id\` para separar carpetas.
- No modifica ni elimina los archivos originales públicos. Tampoco borra carpetas compartidas.
- Es reejecutable: las referencias ya privadas se omiten.
- No ejecutar contra \`RentaDriveDb\` sin una copia verificable, una ventana de mantenimiento y aprobación expresa del operador.

## Ejecución en staging aislado

1. Verificar la configuración del destino privado y tomar respaldo restaurable de SQL Server **y** de \`storage/app/public\`.
2. En staging con datos ficticios o copia saneada:

   \`\`\`bash
   php artisan rentadrive:migrate-legacy-evidence
   php artisan rentadrive:migrate-legacy-evidence --apply --disk=local
   php artisan rentadrive:migrate-legacy-evidence
   \`\`\`

   Para almacenamiento S3 privado usar \`--disk=s3\` tras configurar las credenciales únicamente en el servidor.

3. La última simulación debe mostrar **cero fotos legacy** y **cero errores**. Si hay errores, revisar los expedientes por ID y corregirlos sin retirar los originales.
4. Acceder a las fotos a través de la ruta autenticada de inspecciones y comprobar que un usuario de otra empresa no puede acceder.
5. **Retirada del almacenamiento público:** inventariar los archivos anteriores, comparar contra el respaldo y las referencias de BD de todas las empresas, y retirar manualmente las copias públicas después de la aceptación. No ejecutar borrados masivos por prefijo ni asumir que todos los archivos son de inspecciones.
6. Revisar enlaces simbólicos de \`public/storage\` y la política del servidor. Mientras permanezcan las copias antiguas públicas, la migración de BD **no elimina la exposición de esos archivos**.

No confundir esta operación con la configuración del almacenamiento privado del contrato, los backups o las fotografías del catálogo de vehículos.

## Rollback

Los originales permanecen intactos por defecto. Un rollback de referencias exige restaurar una copia consistente de la BD anterior al traslado y confirmar que esos archivos originales siguen presentes. Nunca revertir automáticamente con \`migrate:rollback\` ni sobreescribir una BD operativa.

## Límites

El proceso de migración de datos requiere el consentimiento operativo y prueba en staging real. El código puede estar integrado y probado en CI sin que ello demuestre que se ejecutó en una instalación comercial.

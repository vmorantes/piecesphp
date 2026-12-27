-- Las coordenadas de Ubicaciones guardan la posición entera: `latitude` y `longitude` pasan de `float` a `double`, como
-- ya las guardan los perfiles. Con `float` se leían con seis cifras y el punto volvía al mapa movido, decenas de metros en
-- el peor caso.
--
-- Para INSTALACIONES QUE YA EXISTEN: una nueva lo trae en `piecesphp_structure.sql`.
--
-- Es UN paso y no hay tarea que ejecutar después. SE PUEDE HACER CON LA APLICACIÓN EN MARCHA, antes o después de desplegar
-- el código, y repetirlo no cambia nada.
--
-- LO GUARDADO NO CAMBIA: cada valor es el mismo número. Lo que se ve de las coordenadas que ya estaban sí, porque antes se
-- leían redondeadas: 4.6097 pasa a verse como 4.6097002029418945. Lo que aquellas perdieron al guardarse no vuelve; una
-- coordenada que se guarde desde ahora conserva catorce cifras, más de lo que mide cualquier dispositivo.

ALTER TABLE `locations_points`
  MODIFY `latitude` double NOT NULL,
  MODIFY `longitude` double NOT NULL;

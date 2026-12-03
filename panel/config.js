// El panel ahora vive en WordPress (plugin wordpress/wannago-panel): /admin redirige allá.
// Para volver al panel con Supabase, borra WG_CMS (las claves de abajo siguen funcionando).
// La clave «publishable» de Supabase es pública por diseño: la seguridad la dan las políticas RLS.
window.WG_CMS = 'https://cms.wannago.com.co/wp-admin/admin.php?page=wannago';
window.WG_SUPABASE = {
  url: 'https://dwrrsnkrbsicqghjhmru.supabase.co',
  clave: 'sb_publishable_zv3Pr1wLDfJErZC-ba2Ihw_NDnIq7k-',
};

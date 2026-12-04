export const CHEF_ACCOUNTING_ROLE_REGEX =
  /chef\s*(comptab|account)|chief\s*account|responsable\s*comptab|accounting\s*chief/i;

export function isChefAccountingUser(authStore, eventData = null) {
  if (!authStore || !authStore.user) return false;
  if (authStore.user.role?.is_super_admin) return true;
  if (typeof authStore.hasPermission === 'function' && authStore.hasPermission('accounting.chef')) {
    return true;
  }
  const roleName = String(authStore.user.role?.name || '');
  if (CHEF_ACCOUNTING_ROLE_REGEX.test(roleName)) {
    return true;
  }
  const rd = eventData?.record_data || eventData?.data;
  if (Array.isArray(rd?.notified_chef_ids) && authStore.user?.id) {
    return rd.notified_chef_ids.map(Number).includes(Number(authStore.user.id));
  }
  return false;
}

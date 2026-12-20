export default [{
  path: 'ai-credit', name: 'ai-credit-platform',
  component: () => import('./ui/element-plus/views/AiCreditPlatform.vue'),
  meta: {
    title: 'AI 额度经营', requiresAuth: true, module: 'ai-credit',
    menu: { section: '商业运营', label: 'AI 额度经营', icon: 'Coin', perm: 'platform.commerce.view' },
  },
}]

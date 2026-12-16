export default [
  {
    path: 'ai-credit/operations',
    name: 'ai-credit-operations',
    component: () => import('./ui/element-plus/views/AiCreditOperations.vue'),
    meta: { title: 'AI 额度经营', requiresAuth: true, module: 'ai-credit', permission: 'ai_credit.view' },
  },
]

<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue'
import axios from 'axios'
import { ElMessage } from 'element-plus'
import { formatFen } from '@multi-tenant-saas/ui-core/money'

const url = '/api/v1/ai-credit/operations/'
const totals = ref<Record<string, number>>({})
const policy = reactive({ enabled: false, sales: false, gift_fen: 500, budget_fen: 0, daily_fen: 0 })
const cards = { available_fen: '可分配库存', held_fen: '已锁库存', wholesale_fen: '采购支出', net_sales_fen: '净销售额', gift_fen: '已赠面值', gift_cost_fen: '赠券采购成本（向上取整）', refund_fen: '退款', outstanding_fen: '用户未消费' }
const busy = ref(false)
const user = ref('')
const amount = ref(500)
const issued = ref('')
const pending = ref<{ user_id: string; amount_fen: number; request_id: string; expires: number }>()
async function run(task?: () => Promise<void>) {
  if (busy.value) return
  busy.value = true
  try {
    await task?.()
    const { data } = (await axios.get(url + 'summary')).data
    totals.value = data.report
    Object.assign(policy, data.policy)
  } catch (e: any) {
    ElMessage.error(e?.response?.data?.message || '未确认结果，请刷新后重试')
  } finally { busy.value = false }
}
function save() {
  void run(async () => {
    await axios.put(url + 'policy', policy)
    ElMessage.success('活动配置已保存')
  })
}
function issue() {
  if (!/^[1-9]\d{0,18}$/.test(user.value)) return ElMessage.warning('请输入有效用户编号')
  if (!pending.value || pending.value.user_id !== user.value || pending.value.amount_fen !== amount.value) {
    pending.value = { user_id: user.value, amount_fen: amount.value, request_id: crypto.randomUUID(), expires: Math.floor(Date.now() / 1000) + 7 * 86400 }
  }
  issued.value = ''
  void run(async () => {
    issued.value = (await axios.post(url + 'issue', pending.value)).data.data.code
    pending.value = undefined
    user.value = ''
  })
}
onMounted(() => run())
</script>

<template>
  <section v-loading="busy">
    <header><h2>AI 额度经营</h2><el-button @click="run()">刷新</el-button>
      <el-button type="primary" @click="$router.push({ name: 'commerce-console-catalog' })">采购额度</el-button></header>
    <el-alert v-if="totals.balance_gap_fen" type="error" :closable="false" :title="'个人账户与批次差额 ' + formatFen(totals.balance_gap_fen)" />
    <el-alert v-if="totals.unbalanced_fen" type="error" :closable="false" :title="'库存差额 ' + formatFen(totals.unbalanced_fen)" />
    <div class="numbers">
      <el-card v-for="(title, key) in cards" :key="key" shadow="never">
        {{ title }}<strong>{{ formatFen(totals[key] || 0) }}</strong>
      </el-card>
    </div>
    <p>待核对用量 {{ totals.unknown_requests || 0 }} 笔　退款处理中 {{ totals.pending_refunds || 0 }} 笔　待发注册礼 {{ totals.pending_welcome || 0 }} 人</p>
    <div class="actions">
      <el-card shadow="never" header="注册礼与零售">
        <el-form label-position="top">
          <el-form-item label="验证后发放注册礼"><el-switch v-model="policy.enabled" /></el-form-item>
          <el-form-item label="每人赠送（分）"><el-input-number v-model="policy.gift_fen" :precision="0" :min="1" /></el-form-item>
          <el-form-item label="日限额（分）"><el-input-number v-model="policy.daily_fen" :precision="0" :min="0" /></el-form-item>
          <el-form-item label="累计预算（分）"><el-input-number v-model="policy.budget_fen" :precision="0" :min="0" /></el-form-item>
          <el-form-item label="允许购买（需支付和推理服务就绪）"><el-switch v-model="policy.sales" /></el-form-item>
          <el-button @click="save" type="primary">保存设置</el-button>
        </el-form>
      </el-card>
      <el-card shadow="never" header="定向发券">
        <el-form label-position="top">
          <el-form-item label="本租户用户编号"><el-input v-model="user" /></el-form-item>
          <el-form-item label="赠送面值（分）"><el-input-number v-model="amount" :precision="0" :min="1" /></el-form-item>
          <p>券码仅限指定用户兑换。发券时锁定库存，7 天内未兑换则释放。</p>
          <el-button type="primary" @click="issue">生成兑换码</el-button>
          <p v-if="issued">兑换码 <code>{{ issued }}</code></p>
        </el-form>
      </el-card>
    </div>
  </section>
</template>

<style scoped>
header { display:flex; align-items:center; margin-bottom:16px }
header h2 { margin-right:auto }
.numbers,.actions { display:grid; gap:12px; grid-template-columns:repeat(auto-fit,minmax(165px,1fr)) }
.actions { grid-template-columns:repeat(auto-fit,minmax(min(100%,340px),1fr)) }
strong { display:block; margin-top:8px; font-size:22px; font-variant-numeric:tabular-nums }
code { user-select:all }
</style>

<script setup lang="ts">
import { onMounted, ref } from 'vue'
import axios from 'axios'
import { ElMessage } from 'element-plus'
import { formatFen } from '@multi-tenant-saas/ui-core/money'

interface Rates { input: number; output: number; cached_input?: number }
interface Overview {
  model: string; minimum: Rates | null; pricing: Rates & { model: string; enabled: boolean }
  active: boolean; face_fen: number; wholesale_fen: number; cost_fen: number; target_margin_fen: number
}
const report = ref<Overview>()
const busy = ref(false)
const url = '/api/v1/admin/ai-credit'
const cards = { face_fen: '累计采购面值', wholesale_fen: '平台批发收入', target_margin_fen: '目标毛利（面值的 5%）', cost_fen: '已结算模型成本' }
async function load(save = false) {
  if (busy.value) return
  busy.value = true
  try {
    if (save) await axios.put(url + '/pricing', report.value?.pricing)
    report.value = (await axios.get(url)).data.data
    if (save) ElMessage.success('已更新平台报价')
  } catch (e: any) {
    ElMessage.error(e?.response?.data?.message || '无法确认结果，请刷新核对')
  } finally { busy.value = false }
}
onMounted(() => load())
</script>
<template>
  <section v-loading="busy">
    <el-page-header title="商业运营" content="AI 额度经营" :icon="null">
      <template #extra><el-button @click="load()">刷新</el-button></template>
    </el-page-header>
    <template v-if="report">
      <section class="totals">
        <el-card v-for="(label, key) in cards" :key="key" shadow="never">
          {{ label }}<h2>{{ formatFen(report[key]) }}</h2>
        </el-card>
      </section>
      <p>全平台累计。模型成本按实际用量汇总后取整到分，未消费面值仍有履约义务。</p>
      <el-card shadow="never">
        <template #header>托管模型 · {{ report.model || '未指定' }} · {{ report.active ? '报价有效' : '暂停服务' }}</template>
        <el-alert v-if="!report.minimum" type="warning" title="需先配置模型和输入、输出成本价" :closable="false" />
        <el-form v-else label-position="top" :disabled="busy">
          <el-form-item label="允许托管推理及新购额度"><el-switch v-model="report.pricing.enabled" /></el-form-item>
          <p>每百万 Token 报价（分）。按供应成本占比 85% 计算，输入最低 {{ report.minimum.input }} 分，输出最低 {{ report.minimum.output }} 分。</p>
          <p v-if="report.minimum.cached_input != null">缓存命中输入按 {{ report.minimum.cached_input }} 分 / 百万 Token 自动计价。</p>
          <el-form-item label="输入"><el-input-number v-model="report.pricing.input" :precision="0" :min="report.minimum.input" :max="100000000" /></el-form-item>
          <el-form-item label="输出"><el-input-number v-model="report.pricing.output" :precision="0" :min="report.minimum.output" :max="100000000" /></el-form-item>
          <el-button type="primary" @click="load(true)">保存平台报价</el-button>
        </el-form>
      </el-card>
    </template>
  </section>
</template>
<style scoped>
.totals { display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:16px;margin:20px 0 }
p { color:var(--el-text-color-secondary);line-height:1.7 }
h2 { margin-bottom:0;font-variant-numeric:tabular-nums }
</style>

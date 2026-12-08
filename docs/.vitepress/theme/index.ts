import DefaultTheme from 'vitepress/theme'
import type { Theme } from 'vitepress'
import BenchmarkDashboard from './components/BenchmarkDashboard.vue'
import './style.css'

export default {
  extends: DefaultTheme,
  enhanceApp({ app }) {
    app.component('BenchmarkDashboard', BenchmarkDashboard)
  },
} satisfies Theme

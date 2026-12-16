import { describe, expect, it } from 'vitest'
import { label, money } from '../src/format'

describe('format', () => {
  it('turns API enum values into readable labels', () => {
    expect(label('PRICE_REDUCTION_PLANNED')).toBe('Price reduction planned')
    expect(label(null)).toBe('')
  })
  it('formats whole-pound prices', () => {
    expect(money(18995)).toBe('£18,995')
  })
})

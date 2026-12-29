'use client'
import { useEffect, useRef, useState } from 'react'

export function LintProbe({ value }: { value: number }) {
  const [state, setState] = useState(0)
  const ref = useRef(0)
  useEffect(() => { setState(value) }, [value])
  ref.current = Math.random()
  return <div>{state}{ref.current}{Date.now()}</div>
}

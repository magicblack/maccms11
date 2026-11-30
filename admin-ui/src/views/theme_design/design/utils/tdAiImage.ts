/** 对齐 mac10 design.html processImageFile：缩放 + 白底 + JPEG base64 */

export type ProcessedAiImage = {
  base64: string
  mime: string
  previewUrl: string
  name: string
}

export async function processAiImageFile(f: File | Blob, name?: string): Promise<ProcessedAiImage | null> {
  const type = f.type || 'image/png'
  if (!/^image\/(png|jpeg|webp|gif)$/.test(type)) {
    return null
  }

  const dataUrl = await readAsDataUrl(f)
  const img = await loadImage(dataUrl)
  const maxE = 1280
  const w = img.width || 1
  const h = img.height || 1
  const scale = Math.min(1, maxE / Math.max(w, h))
  const cw = Math.max(1, Math.round(w * scale))
  const ch = Math.max(1, Math.round(h * scale))
  const cv = document.createElement('canvas')
  cv.width = cw
  cv.height = ch
  const ctx = cv.getContext('2d')
  if (!ctx) return null
  ctx.fillStyle = '#ffffff'
  ctx.fillRect(0, 0, cw, ch)
  ctx.drawImage(img, 0, 0, cw, ch)

  let outUrl: string
  let mime = 'image/jpeg'
  try {
    outUrl = cv.toDataURL('image/jpeg', 0.85)
  } catch {
    outUrl = dataUrl
    mime = type
  }
  const base64 = outUrl.replace(/^data:[^,]+,/, '')
  return {
    base64,
    mime,
    previewUrl: outUrl,
    name: name || (f instanceof File ? f.name : 'clipboard.png'),
  }
}

function readAsDataUrl(f: Blob): Promise<string> {
  return new Promise((resolve, reject) => {
    const r = new FileReader()
    r.onload = () => resolve(String(r.result || ''))
    r.onerror = () => reject(new Error('read failed'))
    r.readAsDataURL(f)
  })
}

function loadImage(src: string): Promise<HTMLImageElement> {
  return new Promise((resolve, reject) => {
    const img = new Image()
    img.onload = () => resolve(img)
    img.onerror = () => reject(new Error('invalid image'))
    img.src = src
  })
}

export function imageFromDataTransfer(dt: DataTransfer | null): File | null {
  if (!dt) return null
  if (dt.items) {
    for (let i = 0; i < dt.items.length; i++) {
      const it = dt.items[i]
      if (it.kind === 'file' && /^image\//.test(it.type || '')) {
        return it.getAsFile()
      }
    }
  }
  if (dt.files) {
    for (let j = 0; j < dt.files.length; j++) {
      if (/^image\//.test(dt.files[j].type || '')) return dt.files[j]
    }
  }
  return null
}

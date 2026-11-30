import { http } from 'msw'
import { macOk, withDelay } from '../utils'

export const uploadHandlers = [
  http.post('/admin/upload/upload', async ({ request }) => {
    await withDelay(300)
    const url = new URL(request.url)
    const flag = url.searchParams.get('flag') || 'site'
    let name = 'image.jpg'
    try {
      const form = await request.formData()
      const file = form.get('file')
      if (file instanceof File && file.name) name = file.name
    } catch {
      /* ignore */
    }
    const safe = name.replace(/[^\w.-]+/g, '_')
    return macOk({
      file: `/upload/${flag}/${Date.now()}_${safe}`,
      type: 'image',
      size: 128,
      flag,
    })
  }),
]

/**
 * 广告投放方式（上传图片 / 广告代码）的界面状态与切换规则。
 *
 * 运营的真实诉求是「传一张图就能上线」，所以默认给图片；懂技术的仍然可以切到代码贴联盟 JS。
 * 存量配置（`content` 非空、没有 `pic`）自动落在「广告代码」，保存后行为与以前完全一致——
 * 切换只改表单上显示哪一块，不会清空另一块的已存值。
 */

export const AD_MODE_IMAGE = 'image'
export const AD_MODE_CODE = 'code'

export type AdMode = typeof AD_MODE_IMAGE | typeof AD_MODE_CODE

/** 只读一份配置，推断该位当前应该停在哪一档。 */
export function inferAdMode(group: Record<string, unknown> | undefined | null): AdMode {
  const content = typeof group?.content === 'string' ? group.content.trim() : ''
  if (content !== '') return AD_MODE_CODE

  const pic = typeof group?.pic === 'string' ? group.pic.trim() : ''
  const picMobile = typeof group?.pic_mobile === 'string' ? group.pic_mobile.trim() : ''
  if (pic !== '' || picMobile !== '') return AD_MODE_IMAGE

  const left = typeof group?.pic_left === 'string' ? group.pic_left.trim() : ''
  const leftMobile = typeof group?.pic_left_mobile === 'string' ? group.pic_left_mobile.trim() : ''
  const right = typeof group?.pic_right === 'string' ? group.pic_right.trim() : ''
  const rightMobile = typeof group?.pic_right_mobile === 'string' ? group.pic_right_mobile.trim() : ''
  if (left !== '' || leftMobile !== '' || right !== '' || rightMobile !== '') return AD_MODE_IMAGE

  // 两者都空：按「运营优先」给图片模式，避免一进来就看到代码框
  return AD_MODE_IMAGE
}

import { systemHandlers } from './system'
import { linkHandlers } from './link'
import { typeHandlers } from './type'
import { topicHandlers } from './topic'
import { gbookHandlers } from './gbook'
import { commentHandlers } from './comment'
import { chatroomHandlers } from './chatroom'
import { danmakuHandlers } from './danmaku'
import { annexHandlers } from './annex'
import { artHandlers } from './art'
import { mangaHandlers } from './manga'
import { vodHandlers } from './vod'
import { actorHandlers } from './actor'
import { roleHandlers } from './role'
import { vodAuditRuleHandlers } from './vodAuditRule'
import { vodplayfailHandlers } from './vodplayfail'
import { uploadHandlers } from './upload'

export const handlers = [
  ...systemHandlers,
  ...linkHandlers,
  ...typeHandlers,
  ...topicHandlers,
  ...gbookHandlers,
  ...commentHandlers,
  ...chatroomHandlers,
  ...danmakuHandlers,
  ...annexHandlers,
  ...artHandlers,
  ...mangaHandlers,
  ...vodHandlers,
  ...actorHandlers,
  ...roleHandlers,
  ...vodAuditRuleHandlers,
  ...vodplayfailHandlers,
  ...uploadHandlers,
]

/** DynamicTable 列表接口类型 */
declare namespace API {
  type TableListResult = {
    items?: unknown[]
    meta?: {
      totalItems?: number
      itemCount?: number
      itemsPerPage?: number
      totalPages?: number
      currentPage?: number
    }
  }
}

export interface BranchRef { id: number; code: string; name: string; type?: string; has_back_store?: boolean }

/** `/auth/me` — the signed-in user. */
export interface Me {
  id: number;
  name: string;
  email: string;
  roles: string[];
  permissions: string[];
  /** May work in every branch (`branches:all` or super-admin). */
  all_branches: boolean;
  /** Branches the user can switch to. */
  branches: BranchRef[];
}

/** Laravel-style paginated list. */
export interface Paginated<T> {
  data: T[];
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

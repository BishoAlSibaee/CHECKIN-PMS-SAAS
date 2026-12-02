export type GrmsCredentialDirection = 'outbound' | 'inbound';
export type PmsProtocol = 'legacy' | 'v1';

export interface GrmsCredential {
  id: number;
  hotel_id: number;
  direction: GrmsCredentialDirection;
  key_id: string;
  is_active: boolean;
  rotated_at: string | null;
  created_at: string;
}

/** Returned once, straight from generate()/rotate() — never fetched again afterwards. */
export interface GeneratedGrmsSecret {
  key_id: string;
  secret: string;
  direction: GrmsCredentialDirection;
}

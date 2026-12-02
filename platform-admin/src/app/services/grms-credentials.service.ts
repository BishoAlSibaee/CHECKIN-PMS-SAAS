import { Injectable } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { Observable } from 'rxjs';
import { environment } from '../../environments/environment';
import { ApiEnvelope } from '../models/auth.model';
import { GeneratedGrmsSecret, GrmsCredential, GrmsCredentialDirection, PmsProtocol } from '../models/grms-credential.model';

@Injectable({ providedIn: 'root' })
export class GrmsCredentialsService {
  constructor(private http: HttpClient) {}

  list(hotelId: number): Observable<ApiEnvelope<GrmsCredential[]>> {
    return this.http.get<ApiEnvelope<GrmsCredential[]>>(
      environment.apiUrl + 'platform-admin/hotels/' + hotelId + '/grms-credentials',
    );
  }

  generate(hotelId: number, direction: GrmsCredentialDirection): Observable<ApiEnvelope<GeneratedGrmsSecret>> {
    return this.http.post<ApiEnvelope<GeneratedGrmsSecret>>(
      environment.apiUrl + 'platform-admin/hotels/' + hotelId + '/grms-credentials',
      { direction },
    );
  }

  rotate(credentialId: number): Observable<ApiEnvelope<GeneratedGrmsSecret>> {
    return this.http.post<ApiEnvelope<GeneratedGrmsSecret>>(
      environment.apiUrl + 'platform-admin/grms-credentials/' + credentialId + '/rotate',
      {},
    );
  }

  updateProtocol(hotelId: number, protocol: PmsProtocol): Observable<ApiEnvelope<{ id: number; pms_protocol: PmsProtocol }>> {
    return this.http.patch<ApiEnvelope<{ id: number; pms_protocol: PmsProtocol }>>(
      environment.apiUrl + 'platform-admin/hotels/' + hotelId + '/grms-protocol',
      { pms_protocol: protocol },
    );
  }
}

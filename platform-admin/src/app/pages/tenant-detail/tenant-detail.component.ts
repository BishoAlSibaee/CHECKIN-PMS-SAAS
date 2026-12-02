import { Component, OnInit, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { TenantsService } from '../../services/tenants.service';
import { GrmsCredentialsService } from '../../services/grms-credentials.service';
import { Hotel, Tenant } from '../../models/tenant.model';
import { GeneratedGrmsSecret, GrmsCredential, GrmsCredentialDirection, PmsProtocol } from '../../models/grms-credential.model';

@Component({
  selector: 'app-tenant-detail',
  standalone: true,
  imports: [FormsModule, RouterLink],
  templateUrl: './tenant-detail.component.html',
  styleUrl: './tenant-detail.component.css',
})
export class TenantDetailComponent implements OnInit {
  readonly tenant = signal<Tenant | null>(null);
  readonly loading = signal(true);
  readonly error = signal<string | null>(null);

  // Edit tenant (rename / activate-deactivate)
  readonly editing = signal(false);
  readonly saving = signal(false);
  readonly editError = signal<string | null>(null);
  editNameAr = '';
  editNameEn = '';

  // Renew subscription
  readonly showRenew = signal(false);
  readonly renewing = signal(false);
  readonly renewError = signal<string | null>(null);
  extendDays: number | null = 30;
  renewNoExpiry = false;

  // Add branch
  readonly showAddBranch = signal(false);
  readonly addingBranch = signal(false);
  readonly addBranchError = signal<string | null>(null);

  hotelNameAr = '';
  hotelNameEn = '';
  buildingsCount = 1;
  floorsCount = 4;
  roomsPerFloor = 10;

  // GRMS linking (per branch)
  readonly grmsDirections: GrmsCredentialDirection[] = ['outbound', 'inbound'];
  readonly expandedHotelId = signal<number | null>(null);
  readonly grmsLoading = signal(false);
  readonly grmsError = signal<string | null>(null);
  readonly grmsCredentials = signal<GrmsCredential[]>([]);
  readonly generatingDirection = signal<GrmsCredentialDirection | null>(null);
  readonly updatingProtocol = signal(false);
  readonly revealedSecret = signal<GeneratedGrmsSecret | null>(null);
  readonly secretCopied = signal(false);

  private tenantId!: number;

  constructor(
    private route: ActivatedRoute,
    private tenantsService: TenantsService,
    private grmsCredentialsService: GrmsCredentialsService,
  ) {}

  ngOnInit(): void {
    this.tenantId = Number(this.route.snapshot.paramMap.get('id'));
    this.load();
  }

  load(): void {
    this.loading.set(true);
    this.error.set(null);

    this.tenantsService.get(this.tenantId).subscribe({
      next: (res) => {
        this.loading.set(false);
        if (res.success) {
          this.tenant.set(res.data);
          this.editNameAr = res.data.name_ar;
          this.editNameEn = res.data.name_en;
        } else {
          this.error.set(res.message || 'تعذر جلب بيانات المستأجر');
        }
      },
      error: (err) => {
        this.loading.set(false);
        this.error.set(err?.error?.message || 'تعذر جلب بيانات المستأجر');
      },
    });
  }

  startEditing(): void {
    const t = this.tenant();
    if (t) {
      this.editNameAr = t.name_ar;
      this.editNameEn = t.name_en;
    }
    this.editError.set(null);
    this.editing.set(true);
  }

  saveEdit(): void {
    this.saving.set(true);
    this.editError.set(null);

    this.tenantsService.update(this.tenantId, { name_ar: this.editNameAr, name_en: this.editNameEn }).subscribe({
      next: (res) => {
        this.saving.set(false);
        if (res.success) {
          this.editing.set(false);
          this.load();
        } else {
          this.editError.set(res.message || 'تعذر حفظ التعديلات');
        }
      },
      error: (err) => {
        this.saving.set(false);
        this.editError.set(err?.error?.message || 'تعذر حفظ التعديلات');
      },
    });
  }

  toggleActive(): void {
    const t = this.tenant();
    if (!t) return;

    const nextState = !t.is_active;
    const confirmed = nextState || confirm('هل أنت متأكد من تعطيل هذا المستأجر؟ سيُمنع جميع مستخدميه من الدخول فورًا.');
    if (!confirmed) return;

    this.tenantsService.update(this.tenantId, { is_active: nextState }).subscribe({
      next: (res) => {
        if (res.success) {
          this.load();
        } else {
          this.error.set(res.message || 'تعذر تحديث حالة المستأجر');
        }
      },
      error: (err) => {
        this.error.set(err?.error?.message || 'تعذر تحديث حالة المستأجر');
      },
    });
  }

  submitRenewal(): void {
    this.renewing.set(true);
    this.renewError.set(null);

    this.tenantsService
      .renew(this.tenantId, this.renewNoExpiry ? { no_expiry: true } : { extend_days: this.extendDays ?? 0 })
      .subscribe({
        next: (res) => {
          this.renewing.set(false);
          if (res.success) {
            this.showRenew.set(false);
            this.load();
          } else {
            this.renewError.set(res.message || 'تعذر تجديد الاشتراك');
          }
        },
        error: (err) => {
          this.renewing.set(false);
          this.renewError.set(err?.error?.message || 'تعذر تجديد الاشتراك');
        },
      });
  }

  submitBranch(): void {
    this.addingBranch.set(true);
    this.addBranchError.set(null);

    this.tenantsService
      .addHotel(this.tenantId, {
        hotel_name_ar: this.hotelNameAr,
        hotel_name_en: this.hotelNameEn,
        buildings_count: this.buildingsCount,
        floors_count: this.floorsCount,
        rooms_per_floor: this.roomsPerFloor,
      })
      .subscribe({
        next: (res) => {
          this.addingBranch.set(false);
          if (res.success) {
            this.showAddBranch.set(false);
            this.hotelNameAr = '';
            this.hotelNameEn = '';
            this.buildingsCount = 1;
            this.floorsCount = 4;
            this.roomsPerFloor = 10;
            this.load();
          } else {
            this.addBranchError.set(res.message || 'تعذر إضافة الفرع');
          }
        },
        error: (err) => {
          this.addingBranch.set(false);
          this.addBranchError.set(err?.error?.message || 'تعذر إضافة الفرع');
        },
      });
  }

  // --- GRMS linking ---

  toggleGrmsPanel(hotel: Hotel): void {
    if (this.expandedHotelId() === hotel.id) {
      this.expandedHotelId.set(null);
      return;
    }

    this.expandedHotelId.set(hotel.id);
    this.revealedSecret.set(null);
    this.loadGrmsCredentials(hotel.id);
  }

  loadGrmsCredentials(hotelId: number): void {
    this.grmsLoading.set(true);
    this.grmsError.set(null);

    this.grmsCredentialsService.list(hotelId).subscribe({
      next: (res) => {
        this.grmsLoading.set(false);
        if (res.success) {
          this.grmsCredentials.set(res.data);
        } else {
          this.grmsError.set(res.message || 'تعذر جلب مفاتيح GRMS');
        }
      },
      error: (err) => {
        this.grmsLoading.set(false);
        this.grmsError.set(err?.error?.message || 'تعذر جلب مفاتيح GRMS');
      },
    });
  }

  /** The current active credential for a direction, if one exists. */
  activeCredential(direction: GrmsCredentialDirection): GrmsCredential | undefined {
    return this.grmsCredentials().find((c) => c.direction === direction && c.is_active);
  }

  generateCredential(hotel: Hotel, direction: GrmsCredentialDirection): void {
    this.generatingDirection.set(direction);
    this.grmsError.set(null);

    this.grmsCredentialsService.generate(hotel.id, direction).subscribe({
      next: (res) => {
        this.generatingDirection.set(null);
        if (res.success) {
          this.revealedSecret.set(res.data);
          this.secretCopied.set(false);
          this.loadGrmsCredentials(hotel.id);
        } else {
          this.grmsError.set(res.message || 'تعذر إنشاء المفتاح');
        }
      },
      error: (err) => {
        this.generatingDirection.set(null);
        this.grmsError.set(err?.error?.message || 'تعذر إنشاء المفتاح');
      },
    });
  }

  rotateCredential(hotel: Hotel, credential: GrmsCredential): void {
    const confirmed = confirm(
      `سيتم إبطال المفتاح الحالي لاتجاه "${credential.direction === 'outbound' ? 'outbound' : 'inbound'}" فورًا واستبداله بآخر جديد. ` +
        'يجب تحديث الطرف الآخر (GRMS) بالمفتاح الجديد فورًا وإلا سينقطع الربط. متابعة؟',
    );
    if (!confirmed) return;

    this.generatingDirection.set(credential.direction);
    this.grmsError.set(null);

    this.grmsCredentialsService.rotate(credential.id).subscribe({
      next: (res) => {
        this.generatingDirection.set(null);
        if (res.success) {
          this.revealedSecret.set(res.data);
          this.secretCopied.set(false);
          this.loadGrmsCredentials(hotel.id);
        } else {
          this.grmsError.set(res.message || 'تعذر تدوير المفتاح');
        }
      },
      error: (err) => {
        this.generatingDirection.set(null);
        this.grmsError.set(err?.error?.message || 'تعذر تدوير المفتاح');
      },
    });
  }

  setProtocol(hotel: Hotel, protocol: PmsProtocol): void {
    if (protocol === hotel.pms_protocol) return;

    if (protocol === 'v1') {
      const hasOutbound = !!this.activeCredential('outbound');
      const hasInbound = !!this.activeCredential('inbound');
      if (!hasOutbound || !hasInbound) {
        const proceed = confirm(
          'لا يوجد مفتاحا outbound وinbound فعّالان بعد لهذا الفرع. التفعيل الآن سيقطع أي تكامل قديم قبل أن يصبح الجديد جاهزًا. متابعة؟',
        );
        if (!proceed) return;
      } else {
        const proceed = confirm('تأكد أن فريق GRMS أكد نجاح الربط بالمفتاحين قبل المتابعة. هل تم التأكيد؟');
        if (!proceed) return;
      }
    } else {
      const proceed = confirm('سيتم إرجاع هذا الفرع إلى بروتوكول GRMS القديم (legacy). متابعة؟');
      if (!proceed) return;
    }

    this.updatingProtocol.set(true);
    this.grmsError.set(null);

    this.grmsCredentialsService.updateProtocol(hotel.id, protocol).subscribe({
      next: (res) => {
        this.updatingProtocol.set(false);
        if (res.success) {
          this.load();
        } else {
          this.grmsError.set(res.message || 'تعذر تحديث البروتوكول');
        }
      },
      error: (err) => {
        this.updatingProtocol.set(false);
        this.grmsError.set(err?.error?.message || 'تعذر تحديث البروتوكول');
      },
    });
  }

  dismissSecret(): void {
    this.revealedSecret.set(null);
    this.secretCopied.set(false);
  }

  copySecret(secret: string): void {
    navigator.clipboard?.writeText(secret).then(() => this.secretCopied.set(true));
  }
}

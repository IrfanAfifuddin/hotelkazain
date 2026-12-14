<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Customer;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminDashboardBookingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $receptionist;

    private Room $room1;

    private Room $room2;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::create([
            'user_name' => 'Admin Test',
            'username' => 'admin_test',
            'password' => bcrypt('password'),
            'role' => 'Admin',
        ]);

        $this->receptionist = User::create([
            'user_name' => 'Receptionist Test',
            'username' => 'receptionist_test',
            'password' => bcrypt('password'),
            'role' => 'Receptionist',
        ]);

        $this->room1 = Room::create([
            'room_number' => '101',
            'room_type' => 'King',
            'room_status' => 'Available',
            'price_5_hours' => 150000,
            'price_8_hours' => 200000,
            'full_day_price' => 350000,
        ]);

        $this->room2 = Room::create([
            'room_number' => '102',
            'room_type' => 'Twin',
            'room_status' => 'Available',
            'price_5_hours' => 150000,
            'price_8_hours' => 200000,
            'full_day_price' => 350000,
        ]);

        // Create an active booking for room2 so it shows as Occupied via time-overlap
        $customer = Customer::create([
            'customer_name' => 'Existing Guest',
            'phone_number' => '081111111111',
            'email' => 'guest@gmail.com',
        ]);
        Booking::create([
            'booking_code' => 'KZN-EXISTING',
            'customer_id' => $customer->id,
            'room_id' => $this->room2->id,
            'booking_type' => 'Short Time 5 Jam',
            'check_in_time' => now('Asia/Jakarta'),
            'check_out_time' => now('Asia/Jakarta')->addHours(3),
            'booking_status' => 'Check-in',
            'payment_status' => 'Paid',
            'total_price' => 150000,
            'source' => 'Offline',
            'payment_method' => 'Cash',
            'number_of_guests' => 1,
        ])->rooms()->attach($this->room2->id, ['price' => 150000]);
    }

    public function test_dashboard_recent_bookings_lists_every_room_of_multi_room_booking(): void
    {
        $booking = Booking::query()->where('booking_code', 'KZN-EXISTING')->firstOrFail();
        $booking->rooms()->attach($this->room1->id, ['price' => 150000]);

        foreach ([route('admin.dashboard'), route('receptionist.dashboard')] as $index => $url) {
            $user = $index === 0 ? $this->admin : $this->receptionist;

            $this->actingAs($user)
                ->get($url)
                ->assertOk()
                ->assertSeeInOrder(['>101<', '>102<', 'King, Twin'], false);
        }
    }

    public function test_booking_list_shows_refund_badge_and_admin_can_complete_refund(): void
    {
        $booking = Booking::query()->where('booking_code', 'KZN-EXISTING')->firstOrFail();
        $booking->forceFill(['needs_refund' => true])->save();

        $this->actingAs($this->admin)->get(route('admin.pemesanan.index'))
            ->assertOk()
            ->assertSeeText('Perlu refund')
            ->assertSeeText('Refund selesai');

        $this->actingAs($this->admin)
            ->patch(route('admin.pemesanan.refund-completed', $booking))
            ->assertRedirect(route('admin.pemesanan.index'));

        $booking->refresh();
        $this->assertFalse($booking->needs_refund);
        $this->assertNotNull($booking->refund_completed_at);
    }

    public function test_receptionist_cannot_complete_refund(): void
    {
        $booking = Booking::query()->where('booking_code', 'KZN-EXISTING')->firstOrFail();
        $booking->forceFill(['needs_refund' => true])->save();

        $this->actingAs($this->receptionist)
            ->patch(route('admin.pemesanan.refund-completed', $booking))
            ->assertForbidden();

        $this->assertTrue($booking->fresh()->needs_refund);
    }

    public function test_admin_dashboard_displays_tambah_pemesanan_button_and_modal(): void
    {
        $response = $this->actingAs($this->admin)->get(route('admin.dashboard'));

        $response->assertOk();
        $response->assertSee('Tambah Pemesanan');
        $response->assertSee('id="createBookingModal"', false);
        $response->assertSee('id="modal_customer_name"', false);
        $response->assertSee('id="modal_booking_type"', false);
        $response->assertSee('data-booking-type="Short Time 5 Jam"', false);
        $response->assertSeeInOrder([
            'Data Customer',
            'Tipe dan Durasi',
            'Tipe durasi pemesanan',
            'Jadwal Check-in & Check-out',
            'Waktu check-in',
            'Waktu check-out (otomatis)',
            'Pilih Kamar',
            'Pilih satu atau lebih kamar yang tersedia',
            'Pembayaran',
        ], false);
        // Multi-room checkbox UI - check room 101 is available
        $response->assertSee('No. 101');
        $response->assertSee('King Bed');
        // Semua kamar tetap dirender (termasuk Occupied), JS yang handle enable/disable
        $response->assertSee('No. 102');
        $response->assertSee('Twin Bed');
        $response->assertDontSee('<option value="QRIS">QRIS</option>', false);
    }

    public function test_dashboard_available_count_plus_occupied_and_cleaning_equals_total_rooms(): void
    {
        $response = $this->actingAs($this->admin)->get(route('admin.dashboard'));

        $total = Room::count();
        $occupied = $response->viewData('occupiedCount');
        $cleaning = $response->viewData('cleaningCount');
        $available = $response->viewData('availableCount');

        $this->assertSame($total, $available + $occupied + $cleaning);
    }

    public function test_admin_can_create_booking_via_ajax_from_dashboard(): void
    {
        $payload = [
            'customer_name' => 'Ahmad Dani',
            'phone_number' => '081987654321',
            'email' => 'ahmad@gmail.com',
            'room_ids' => [$this->room1->id],
            'booking_type' => 'Short Time 5 Jam',
            'check_in_time' => now('Asia/Jakarta')->addHour()->format('Y-m-d H:i:s'),
            'booking_status' => 'Check-in',
            'payment_method' => 'Cash',
        ];

        $response = $this->actingAs($this->admin)
            ->postJson(route('admin.pemesanan.store'), $payload);

        $response->assertStatus(201);
        $response->assertJson([
            'success' => true,
        ]);
        $response->assertJsonStructure([
            'success',
            'message',
            'booking_code',
            'booking' => [
                'id',
                'booking_code',
                'customer_name',
                'phone_number',
                'room_number',
                'room_type',
                'room_count',
                'check_in_formatted',
                'check_out_formatted',
                'check_in_clock',
                'check_out_clock',
                'booking_status',
                'booking_type',
                'payment_method',
                'total_price_formatted',
            ],
            'stats' => [
                'available',
                'occupied',
                'today_check_in',
                'today_check_out',
            ],
        ]);

        // Cek database
        $this->assertDatabaseHas('customers', [
            'phone_number' => '081987654321',
            'customer_name' => 'Ahmad Dani',
        ]);

        $this->assertDatabaseHas('bookings', [
            'booking_status' => 'Check-in',
            'payment_status' => 'Paid',
            'total_price' => 150000,
        ]);

        // Status kamar harus sinkron berubah menjadi Occupied
        $this->room1->refresh();
        $this->assertEquals('Occupied', $this->room1->room_status);
    }

    public function test_new_booking_with_same_email_keeps_previous_customer_name(): void
    {
        $existingCustomer = Customer::create([
            'customer_name' => 'Pelanggan Lama',
            'phone_number' => '081122334455',
            'email' => 'lama@gmail.com',
        ]);

        $response = $this->actingAs($this->admin)
            ->postJson(route('admin.pemesanan.store'), [
                'customer_name' => 'Pelanggan Baru',
                'phone_number' => '081199887766',
                'email' => 'lama@gmail.com',
                'room_ids' => [$this->room1->id],
                'booking_type' => 'Full Day',
                'check_in_time' => now('Asia/Jakarta')->addHour()->format('Y-m-d H:i:s'),
                'booking_status' => 'Confirmed',
                'payment_method' => 'Cash',
            ]);

        $response->assertStatus(201);

        $this->assertSame('Pelanggan Lama', $existingCustomer->fresh()->customer_name);
        $this->assertSame('081122334455', $existingCustomer->fresh()->phone_number);
        $this->assertDatabaseHas('customers', [
            'customer_name' => 'Pelanggan Baru',
            'email' => 'lama@gmail.com',
        ]);
        $this->assertEquals(2, Customer::where('email', 'lama@gmail.com')->count());
    }

    public function test_admin_cannot_create_booking_with_qris(): void
    {
        $response = $this->actingAs($this->admin)->postJson(route('admin.pemesanan.store'), [
            'customer_name' => 'Ahmad Dani',
            'phone_number' => '081987654321',
            'email' => 'ahmad@gmail.com',
            'room_ids' => [$this->room1->id],
            'booking_type' => 'Short Time 5 Jam',
            'check_in_time' => now('Asia/Jakarta')->addHour()->format('Y-m-d H:i:s'),
            'booking_status' => 'Check-in',
            'payment_method' => 'QRIS',
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('payment_method');
        // 1 existing booking from setUp (room2)
        $this->assertDatabaseCount('bookings', 1);
    }

    public function test_prevent_double_booking_overlap_returns_json_422(): void
    {
        $checkIn = now('Asia/Jakarta')->addHour();
        $checkOut = (clone $checkIn)->addHours(5);

        // Booking 1 yang sudah ada
        Booking::create([
            'room_id' => $this->room1->id,
            'customer_id' => Customer::create([
                'customer_name' => 'Tamu Pertama',
                'phone_number' => '082222222222',
                'email' => 'tamu1@gmail.com',
            ])->id,
            'booking_code' => 'KZN-EXIST-01',
            'booking_type' => 'Short Time 5 Jam',
            'check_in_time' => $checkIn,
            'check_out_time' => $checkOut,
            'booking_status' => 'Check-in',
            'payment_method' => 'Cash',
            'payment_status' => 'Paid',
            'total_price' => 150000,
            'source' => 'Offline',
        ]);

        // Coba booking kamar yang sama pada waktu yang tumpang tindih
        $payloadOverlap = [
            'customer_name' => 'Tamu Kedua',
            'phone_number' => '083333333333',
            'email' => 'tamu2@gmail.com',
            'room_ids' => [$this->room1->id],
            'booking_type' => 'Short Time 5 Jam',
            'check_in_time' => (clone $checkIn)->addHours(2)->format('Y-m-d H:i:s'),
            'booking_status' => 'Confirmed',
            'payment_method' => 'Cash',
        ];

        $response = $this->actingAs($this->admin)
            ->postJson(route('admin.pemesanan.store'), $payloadOverlap);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['room_ids']);
    }

    public function test_validation_fails_when_required_fields_missing(): void
    {
        $response = $this->actingAs($this->admin)
            ->postJson(route('admin.pemesanan.store'), []);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors([
            'customer_name',
            'phone_number',
            'email',
            'room_ids',
            'booking_type',
            'check_in_time',
            'booking_status',
            'payment_method',
        ]);
    }

    public function test_traditional_form_submission_still_redirects_correctly(): void
    {
        $payload = [
            'customer_name' => 'Siti Aminah',
            'phone_number' => '085566778899',
            'email' => 'siti@gmail.com',
            'room_ids' => [$this->room1->id],
            'booking_type' => 'Short Time 8 Jam',
            'check_in_time' => now('Asia/Jakarta')->addHour()->format('Y-m-d H:i:s'),
            'booking_status' => 'Confirmed',
            'payment_method' => 'Cash',
        ];

        $response = $this->actingAs($this->admin)
            ->post(route('admin.pemesanan.store'), $payload);

        $response->assertRedirect(route('admin.pemesanan.index'));
        $response->assertSessionHas('success');
    }

    public function test_booking_fails_when_customer_name_contains_numbers_or_phone_contains_letters_for_both_roles(): void
    {
        $invalidPayload = [
            'customer_name' => '12313',
            'phone_number' => 'sdassdasd',
            'email' => 'test@gmail.com',
            'room_ids' => [$this->room1->id],
            'booking_type' => 'Short Time 5 Jam',
            'check_in_time' => now('Asia/Jakarta')->addHour()->format('Y-m-d H:i:s'),
            'booking_status' => 'Check-in',
            'payment_method' => 'Cash',
        ];

        // Admin role
        $adminResponse = $this->actingAs($this->admin)
            ->postJson(route('admin.pemesanan.store'), $invalidPayload);

        $adminResponse->assertStatus(422);
        $adminResponse->assertJsonValidationErrors(['customer_name', 'phone_number']);

        // Receptionist role
        $receptionistResponse = $this->actingAs($this->receptionist)
            ->postJson(route('receptionist.pemesanan.store'), $invalidPayload);

        $receptionistResponse->assertStatus(422);
        $receptionistResponse->assertJsonValidationErrors(['customer_name', 'phone_number']);
    }

    public function test_booking_fails_when_email_format_is_invalid_for_both_roles(): void
    {
        $payload = [
            'customer_name' => 'Budi Santoso',
            'phone_number' => '081234567890',
            'email' => 'budi@domain-tidak-ada-xyz123.com',
            'room_ids' => [$this->room1->id],
            'booking_type' => 'Short Time 5 Jam',
            'check_in_time' => now('Asia/Jakarta')->addHour()->format('Y-m-d H:i:s'),
            'booking_status' => 'Confirmed',
            'payment_method' => 'Cash',
        ];

        $roles = [
            'Admin' => [$this->admin, 'admin.pemesanan.store'],
            'Receptionist' => [$this->receptionist, 'receptionist.pemesanan.store'],
        ];

        $invalidEmails = [
            'budi@domain-tidak-ada-xyz123.com',
            'budi@mial.com',
            'budi@moal.com',
        ];

        foreach ($invalidEmails as $email) {
            $payload['email'] = $email;

            foreach ($roles as [$user, $routeName]) {
                $response = $this->actingAs($user)
                    ->postJson(route($routeName), $payload);

                $response->assertUnprocessable()
                    ->assertJsonValidationErrors([
                        'email' => 'Domain email tidak valid atau tidak aktif.',
                    ]);
            }

            $this->assertDatabaseMissing('customers', ['email' => $email]);
        }

        $this->assertDatabaseCount('bookings', 1);
    }
}

<script setup>
defineProps({
	items: { type: Array, required: true },
})
</script>

<template>
	<div class="grocycompanion__plan-table-wrapper">
		<table class="grocycompanion__plan-table">
			<thead>
				<tr>
					<th>Row</th>
					<th>Product</th>
					<th>Quantity</th>
					<th>Unit</th>
					<th>Stock unit</th>
					<th>Amount</th>
					<th>Location</th>
					<th>Note</th>
				</tr>
			</thead>
			<tbody>
				<tr v-for="item in items" :key="item.row_id">
					<td :title="item.row_id">#{{ String(item.row_id).slice(0, 8) }}</td>
					<td>{{ item.product_name }}</td>
					<td>{{ item.quantity }}</td>
					<td>{{ item.unit }}</td>
					<td>{{ item.stock_unit }}</td>
					<td class="grocycompanion__amount">{{ item.amount }}</td>
					<td>{{ item.location_name }} ({{ item.location_id }})</td>
					<td class="grocycompanion__note">{{ item.note }}</td>
				</tr>
			</tbody>
		</table>
	</div>
</template>

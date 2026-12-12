output "instance_id" {
  description = "ID of the single EC2 instance"
  value       = aws_instance.churchcrm.id
}

output "public_ip" {
  description = "Public IPv4 address of the EC2 instance"
  value       = aws_instance.churchcrm.public_ip
}

output "data_volume_id" {
  description = "ID of the attached EBS data volume"
  value       = aws_ebs_volume.churchcrm_data.id
}
